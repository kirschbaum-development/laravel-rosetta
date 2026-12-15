<?php

namespace Tests\Parity;

use App\Jobs\FindDuplicateContacts;
use Carbon\CarbonImmutable;
use Database\Seeders\ContactSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Rosetta\Testing\ForeignWorker;
use Rosetta\Testing\PhpWorker;
use Tests\TestCase;

/**
 * Checks that the Go and Rust ports of FindDuplicateContacts have the same
 * effects as the PHP implementation, the job's handle(), on the same data.
 *
 * Run with `vendor/bin/phpunit -c phpunit.parity.xml`. It needs Redis, Go and
 * Rust (or prebuilt workers in ROSETTA_WORKER_GO and ROSETTA_WORKER_RUST), and
 * the test databases bin/setup creates. Rows are committed, because the
 * workers are other processes; the seeder truncates the CRM's tables first.
 */
class FindDuplicateContactsParityTest extends TestCase
{
    /** Two contacts a person would call the same, and one they wouldn't. */
    private const KNOWN = [
        ['id' => 9001, 'normalized_name' => 'zora quintana'],
        ['id' => 9002, 'normalized_name' => 'zora quintanna'],
        ['id' => 9003, 'normalized_name' => 'zack morris'],
    ];

    private CarbonImmutable $started;

    protected function setUp(): void
    {
        parent::setUp();

        $crm = DB::connection('crm');

        // The seeder truncates the CRM's tables: only ever on a test database.
        if (! str_ends_with($crm->getDatabaseName(), '_test')) {
            $this->fail("The CRM connection points at [{$crm->getDatabaseName()}], not a test database. Run the parity tests with -c phpunit.parity.xml.");
        }

        $this->artisan('migrate', ['--database' => 'crm', '--path' => 'database/migrations/2026_12_07_000001_create_crm_tables.php', '--force' => true]);
        $this->seed(ContactSeeder::class);

        $crm->table('contacts')->insert(array_map(fn (array $contact) => $contact + [
            'first_name' => ucfirst(strtok($contact['normalized_name'], ' ')),
            'last_name' => ucfirst((string) strtok(' ')),
            'email' => str_replace(' ', '.', $contact['normalized_name']).'@example.com',
            'phone' => '+1 (555) 000-0000',
            'company' => 'Acme Corp',
        ], self::KNOWN));

        $this->started = CarbonImmutable::now('UTC')->startOfSecond();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ports(): array
    {
        return ['go' => ['go'], 'rust' => ['rust']];
    }

    #[DataProvider('ports')]
    public function test_the_port_finds_the_same_duplicates_as_php(string $port): void
    {
        [$php, $foreign] = [$this->newRun(), $this->newRun()];

        PhpWorker::run(new FindDuplicateContacts($php))->assertSucceeded();
        $this->worker($port)->run(new FindDuplicateContacts($foreign))->assertSucceeded();

        $this->assertSame('finished', $this->runRow($php)['status']);
        $this->assertSame($this->runRow($php), $this->runRow($foreign));
        $this->assertSame($this->pairs($php), $this->pairs($foreign));

        // The answer a person knows, so both can't pass by being equally wrong.
        $pairs = array_map(fn (array $pair) => [$pair[0], $pair[1]], $this->pairs($foreign));
        $this->assertContains([9001, 9002], $pairs, 'zora quintana and zora quintanna are duplicates.');
        $this->assertNotContains([9001, 9003], $pairs, 'zora quintana and zack morris are not.');
    }

    #[DataProvider('ports')]
    public function test_the_port_fails_the_run_like_php_on_an_empty_name(string $port): void
    {
        DB::connection('crm')->table('contacts')->where('id', 7)->update(['normalized_name' => '']);
        [$php, $foreign] = [$this->newRun(), $this->newRun()];

        PhpWorker::run(new FindDuplicateContacts($php))->assertFailed('Uninitialized string offset');
        $this->worker($port)->run(new FindDuplicateContacts($foreign))->assertFailed('contact 7 has an empty normalized name');

        // The same outcome and writes; only the error's wording is each language's own.
        $this->assertSame('failed', $this->runRow($php)['status']);
        $this->assertSame($this->runRow($php), $this->runRow($foreign));
        $this->assertSame([], $this->pairs($php));
        $this->assertSame([], $this->pairs($foreign));
    }

    private function worker(string $port): ForeignWorker
    {
        $crm = config('database.connections.crm');
        $credentials = $crm['username'].($crm['password'] !== '' && $crm['password'] !== null ? ':'.rawurlencode($crm['password']) : '');

        $worker = $port === 'go' ? ForeignWorker::go(base_path('../go')) : ForeignWorker::rust(base_path('../rust'));

        return $worker
            // In CI, the workers are built once in their own jobs.
            ->usingBinary(env('ROSETTA_WORKER_'.strtoupper($port)))
            ->environment([
                // The CRM's test database, under the name the Go and Rust apps read.
                'CRM_DATABASE_URL' => "postgres://{$credentials}@{$crm['host']}:{$crm['port']}/{$crm['database']}",
                // The worker's own test database, where it keeps failed jobs.
                'DATABASE_URL' => (string) env(strtoupper($port).'_TEST_DATABASE_URL'),
            ])
            ->sharing('crm');
    }

    private function newRun(): int
    {
        return DB::connection('crm')->table('dedupe_runs')->insertGetId([
            'engine' => 'parity', 'status' => 'queued', 'threshold' => 0.93, 'queued_at' => now(),
        ]);
    }

    /**
     * A run's row, without what legitimately differs between two runs: its
     * ID, when it was queued, and how long each step took. The times it
     * started and finished must be during the test, in whole seconds, as
     * Laravel PHP writes them; an error is compared by its presence.
     *
     * @return array<string, mixed>
     */
    private function runRow(int $id): array
    {
        $row = (array) DB::connection('crm')->table('dedupe_runs')->find($id);

        foreach (['started_at', 'finished_at'] as $column) {
            $row[$column] = match (true) {
                $row[$column] === null => null,
                str_contains($row[$column], '.') => "fractional seconds ({$row[$column]})",
                CarbonImmutable::parse($row[$column], 'UTC')->between($this->started, CarbonImmutable::now('UTC')) => 'during the test, in whole seconds',
                default => "outside the test ({$row[$column]})",
            };
        }

        unset($row['id'], $row['queued_at'], $row['load_ms'], $row['compute_ms'], $row['write_ms']);
        $row['error'] = $row['error'] !== null;

        return $row;
    }

    /**
     * A run's pairs in insert order, with scores as PostgreSQL stores them,
     * as text, so the comparison is exact.
     *
     * @return list<array{int, int, string}>
     */
    private function pairs(int $runId): array
    {
        return DB::connection('crm')->table('duplicate_pairs')
            ->where('dedupe_run_id', $runId)
            ->orderBy('id')
            ->selectRaw('contact_id, duplicate_id, score::text as score')
            ->get()
            ->map(fn ($pair) => [(int) $pair->contact_id, (int) $pair->duplicate_id, $pair->score])
            ->all();
    }
}
