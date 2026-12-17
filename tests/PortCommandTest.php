<?php

namespace Rosetta\Tests;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Rosetta\Concerns\Portable;
use Rosetta\Console\PortCommand;
use Rosetta\Contracts\PortableJob;
use Rosetta\Tests\Fixtures\Handlers\ProcessThingHandler;
use Rosetta\Tests\Fixtures\Jobs\RetryWindow;
use Rosetta\Tests\Fixtures\Jobs\ScoreContact;
use Rosetta\Tests\Fixtures\Jobs\SyncContact;

class PortCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->useAppPath(__DIR__.'/Fixtures');
        PortCommand::$detectAgentUsing = fn () => null;
        $this->dir = sys_get_temp_dir().'/rosetta-port-'.bin2hex(random_bytes(4));

        File::ensureDirectoryExists("{$this->dir}/go/jobs");
        File::put("{$this->dir}/go/go.mod", "module app\n\nrequire go.laravel.com v0.2.0\n");
        File::put("{$this->dir}/go/jobs/jobs.go", "package jobs\n\n// All lists every job.\nvar All = []any{}\n");
        File::put("{$this->dir}/go/.env", "QUEUE_CONNECTION=redis\nREDIS_DB=15\nREDIS_QUEUE=go\n");
        File::put("{$this->dir}/go/AGENTS.md", "# Conventions\n");

        File::ensureDirectoryExists("{$this->dir}/rust/src/jobs");
        File::put("{$this->dir}/rust/Cargo.toml", "[dependencies]\nlaravel-rust = { version = \"0.2\", features = [\"redis\"] }\n");
        File::put("{$this->dir}/rust/src/lib.rs", "mod app;\npub mod config;\npub mod events;\npub mod models;\n");

        Schema::connection('testing')->create('people', function ($table) {
            $table->id();
            $table->string('name');
        });
        Schema::connection('testing')->create('scores', function ($table) {
            $table->foreignId('person_id');
            $table->float('score')->nullable();
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory($this->app->storagePath('rosetta'));
        PortCommand::$detectAgentUsing = null;

        parent::tearDown();
    }

    public function test_it_writes_the_go_job_and_registers_it(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();

        $stub = File::get("{$this->dir}/go/jobs/score_contact.go");
        $this->assertMatchesRegularExpression('/ContactID\s+int64\s+`json:"contact_id"`/', $stub);
        $this->assertMatchesRegularExpression('/Channel\s+string\s+`json:"channel"`\s+\/\/ one of "email", "phone"/', $stub);
        $this->assertMatchesRegularExpression('/Address\s+\*Address\s+`json:"address"`/', $stub);
        $this->assertMatchesRegularExpression('/Weight\s+float64\s+`json:"weight"`\s+\/\/ PHP default: 1.5/', $stub);
        $this->assertStringContainsString('func (ScoreContact) JobName() string { return "score-contact" }', $stub);
        $this->assertStringContainsString('return errors.New("ScoreContact: not ported yet")', $stub);
        $this->assertMatchesRegularExpression('/type Address struct \{\s+City\s+string\s+`json:"city"`\s+PostalCode\s+\*string\s+`json:"postal_code"`/', $stub);

        $this->assertSame("package jobs\n\n// All lists every job.\nvar All = []any{\n\tScoreContact{},\n}\n", File::get("{$this->dir}/go/jobs/jobs.go"));
    }

    public function test_go_registration_matches_the_entire_job_name(): void
    {
        $registry = "{$this->dir}/go/jobs/jobs.go";
        File::put($registry, "package jobs\n\nvar All = []any{\n\tResyncContact{},\n\tBulkSyncContact{},\n}\n");

        $this->artisan('rosetta:port', ['job' => SyncContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();

        $this->assertStringContainsString("\n\tSyncContact{},\n", File::get($registry));
    }

    public function test_the_prompt_has_the_job_its_code_and_its_tables(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-go.md'));

        $this->assertStringContainsString('# Port the `score-contact` job from PHP to Go', $prompt);
        $this->assertStringContainsString('The Go app\'s worker reads it (`REDIS_QUEUE=go`', $prompt);
        $this->assertStringContainsString('"contact_id": 42', $prompt);
        $this->assertStringContainsString('"weight": 1.5', $prompt);
        $this->assertStringContainsString('AGENTS.md` first', $prompt);
        $this->assertStringContainsString('**Port `failed()`** into a `Failed(ctx context.Context, err error) error` method', $prompt);
        $this->assertStringContainsString('**Keep the PHP job\'s `handle()` and `failed()`**', $prompt);
        $this->assertStringNotContainsString('Remove the PHP job', $prompt);
        $this->assertStringContainsString('in whole seconds (`Y-m-d H:i:s`)', $prompt);
        $this->assertStringContainsString('such as `$name[0]` on an empty string, throws', $prompt);
        $this->assertStringContainsString('Take its expected values from running the PHP code', $prompt);
        $this->assertStringContainsString('so its `UnmarshalJSON` fills them in the same way', $prompt);
        $this->assertStringContainsString('  - Floats PHP writes to the database are converted to text with 14 significant digits', $prompt);
        $this->assertStringContainsString('  - On arm64, Go may fuse `a*b + c` into one multiply-add', $prompt);

        // The job, the classes it uses (one found without an import), not vendor code.
        foreach (['Jobs/ScoreContact.php', 'Support/Scorer.php', 'Support/Weights.php', 'Data/Channel.php', 'Data/Address.php'] as $file) {
            $this->assertStringContainsString($file.'`', $prompt);
        }
        $this->assertStringNotContainsString('Illuminate', substr($prompt, 0, strpos($prompt, '## The PHP code')));

        // The tables, with columns read from the database.
        $this->assertStringContainsString('### `people`', $prompt);
        $this->assertStringContainsString('| `name` | varchar | no |', $prompt);
        $this->assertStringContainsString('### `scores`', $prompt);
        $this->assertStringContainsString('The job uses the PHP app\'s `testing` connection: sqlite, database `:memory:`.', $prompt);
    }

    public function test_the_php_retry_policy_moves_with_the_job(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/rust"])->assertSuccessful();

        $go = File::get("{$this->dir}/go/jobs/score_contact.go");
        $this->assertStringContainsString("func (ScoreContact) JobOptions() queue.Options {\n\treturn queue.Options{Tries: 3, Backoff: []time.Duration{5 * time.Second, 30 * time.Second}, Timeout: 2 * time.Minute}\n}", $go);
        $this->assertStringContainsString("import (\n\t\"context\"\n\t\"encoding/json\"\n\t\"errors\"\n\t\"time\"\n\n\t\"go.laravel.com/queue\"\n)", $go);
        $this->assertStringContainsString('// JobOptions is the PHP job\'s retry policy ($tries, $timeout, $backoff).', $go);

        $rust = File::get("{$this->dir}/rust/src/jobs/score_contact.rs");
        $this->assertStringContainsString('#[job(name = "score-contact", tries = 3, backoff = [5.seconds(), 30.seconds()], timeout = 2.minutes())]', $rust);

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-go.md'));
        $this->assertStringContainsString("The PHP job's retry policy (`\$tries`, `\$timeout`, `\$backoff`) is already in `JobOptions()`", $prompt);
    }

    public function test_retry_for_alone_generates_a_retry_window_in_both_languages(): void
    {
        $this->artisan('rosetta:port', ['job' => RetryWindow::class, 'app' => "{$this->dir}/go"])->assertSuccessful();
        $this->artisan('rosetta:port', ['job' => RetryWindow::class, 'app' => "{$this->dir}/rust"])->assertSuccessful();

        $go = File::get("{$this->dir}/go/jobs/retry_window.go");
        $this->assertStringContainsString('"time"', $go);
        $this->assertStringContainsString('return queue.Options{RetryFor: 10 * time.Minute}', $go);
        $this->assertStringContainsString('retry policy (RETRY_FOR)', $go);

        $rust = File::get("{$this->dir}/rust/src/jobs/retry_window.rs");
        $this->assertStringContainsString('#[job(name = "retry-window", retry_for = 10.minutes())]', $rust);
        $prompt = File::get($this->app->storagePath('rosetta/port-retry-window-go.md'));
        $this->assertStringContainsString('retry policy (`RETRY_FOR`)', $prompt);
    }

    public function test_the_php_defaults_fill_omitted_fields(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/rust"])->assertSuccessful();

        // Go: UnmarshalJSON starts from the defaults; json.Unmarshal overwrites what the payload has.
        $go = File::get("{$this->dir}/go/jobs/score_contact.go");
        $this->assertStringContainsString("func (v *ScoreContact) UnmarshalJSON(data []byte) error {\n\ttype plain ScoreContact\n\tp := plain{Weight: 1.5}\n", $go);
        $this->assertStringNotContainsString('func (v *Address) UnmarshalJSON', $go, 'Address has no default but null.');

        $this->artisan('rosetta:port', ['job' => SyncContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();
        $this->assertStringContainsString('Tags: []any{}', File::get("{$this->dir}/go/jobs/sync_contact.go"));

        // Rust: serde's default functions, which Queueable reads.
        $rust = File::get("{$this->dir}/rust/src/jobs/score_contact.rs");
        $this->assertStringContainsString("    #[serde(default = \"default_score_contact_weight\")]\n    pub weight: f64,", $rust);
        $this->assertStringContainsString("fn default_score_contact_weight() -> f64 {\n    1.5\n}", $rust);
    }

    public function test_the_parity_test_option_writes_a_failing_skeleton_and_its_phpunit_config(): void
    {
        $this->usePhpApp('<testsuite name="Unit"><directory>tests/Unit</directory></testsuite>');

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go", '--parity-test' => true])
            ->expectsOutputToContain('fill in its TODOs')
            ->doesntExpectOutputToContain('phpunit.xml runs every test')
            ->assertSuccessful();

        $test = File::get("{$this->dir}/php/tests/Parity/ScoreContactParityTest.php");
        $this->assertStringContainsString("\$this->fail('This parity test is a skeleton: fill in its TODOs, then delete this line.');", $test);
        $this->assertStringContainsString('PhpWorker::run(new ScoreContact(contactId: 1 /* TODO */, channel: \\Rosetta\\Tests\\Fixtures\\Data\\Channel::Email /* TODO */))->assertSucceeded();', $test);
        $this->assertStringContainsString("return ForeignWorker::go(base_path('../go'))", $test);
        $this->assertStringContainsString("->usingBinary(env('ROSETTA_WORKER_GO'))", $test);
        $this->assertStringContainsString("->connection('rosetta')", $test);
        $this->assertStringContainsString('->timeout(150)', $test);
        $this->assertStringContainsString("->sharing('testing');", $test);
        $this->assertStringContainsString("// 'TESTING_DATABASE_URL' => 'postgres://postgres@127.0.0.1/testing_test',", $test);
        $this->assertSame(0, $this->lint($test), 'The skeleton is valid PHP.');

        $config = File::get("{$this->dir}/php/phpunit.parity.xml");
        $this->assertStringContainsString('<testsuite name="Parity">', $config);
        $this->assertStringContainsString('<directory>tests/Parity</directory>', $config);
        $this->assertStringNotContainsString('tests/Unit', $config);
        $this->assertStringContainsString('<env name="APP_ENV" value="testing"/>', $config, 'The app\'s own settings are kept.');

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-go.md'));
        $this->assertStringContainsString('**Complete the parity test** `php/tests/Parity/ScoreContactParityTest.php`', $prompt);
        $this->assertStringContainsString('with `vendor/bin/phpunit -c phpunit.parity.xml` until it passes', $prompt);

        // A completed test is never overwritten.
        File::put("{$this->dir}/php/tests/Parity/ScoreContactParityTest.php", '<?php // completed');
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go", '--parity-test' => true])
            ->expectsOutputToContain('kept: it exists')
            ->assertSuccessful();
        $this->assertSame('<?php // completed', File::get("{$this->dir}/php/tests/Parity/ScoreContactParityTest.php"));
    }

    public function test_it_warns_when_the_default_suite_would_run_the_parity_test(): void
    {
        $this->usePhpApp('<testsuite name="All"><directory>tests</directory></testsuite>');

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go", '--parity-test' => true])
            ->expectsOutputToContain('phpunit.xml runs every test under tests/')
            ->assertSuccessful();
    }

    public function test_the_prompt_points_at_the_payload_fixture(): void
    {
        $this->usePhpApp('<testsuite name="Unit"><directory>tests/Unit</directory></testsuite>');
        File::ensureDirectoryExists("{$this->dir}/php/tests/rosetta");
        File::put("{$this->dir}/php/tests/rosetta/score-contact.json", '{"version": 1, "job": "score-contact", "data": {}}');

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-go.md'));
        $this->assertStringContainsString('**Test the payload:** `php/tests/rosetta/score-contact.json` is a reviewed sample', $prompt);
    }

    public function test_it_writes_the_rust_job_and_its_module(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/rust"])->assertSuccessful();

        $stub = File::get("{$this->dir}/rust/src/jobs/score_contact.rs");
        $this->assertStringContainsString("#[derive(Debug, Clone, Queueable)]\npub struct ScoreContact {", $stub);
        $this->assertStringContainsString('    pub contact_id: i64,', $stub);
        $this->assertStringContainsString('    pub address: Option<Address>,', $stub);
        $this->assertStringContainsString('#[job(name = "score-contact", tries = 3', $stub);
        $this->assertStringContainsString('#[derive(Debug, Clone, PartialEq, serde::Serialize, serde::Deserialize)]'."\npub struct Address {", $stub);
        $this->assertSame("pub mod score_contact;\n", File::get("{$this->dir}/rust/src/jobs/mod.rs"));
        $this->assertSame("mod app;\npub mod config;\npub mod events;\npub mod jobs;\npub mod models;\n", File::get("{$this->dir}/rust/src/lib.rs"));

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-rust.md'));
        $this->assertStringContainsString('`async fn failed(self, error: &laravel::Error)`', $prompt);
        $this->assertStringContainsString('Check that the Rust app\'s worker reads the `go` queue', $prompt);
    }

    public function test_running_it_again_keeps_the_ported_code(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])->assertSuccessful();
        File::put("{$this->dir}/go/jobs/score_contact.go", '// ported');

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->expectsOutputToContain('exists; --force overwrites it')
            ->assertSuccessful();

        $this->assertSame('// ported', File::get("{$this->dir}/go/jobs/score_contact.go"));
        $this->assertSame(1, substr_count(File::get("{$this->dir}/go/jobs/jobs.go"), 'ScoreContact{}'));
    }

    public function test_a_person_gets_the_command_to_hand_the_prompt_to_an_agent(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->expectsOutputToContain('Next: give the prompt to your coding agent')
            ->expectsOutputToContain('claude "$(cat ')
            ->doesntExpectOutputToContain('# Port the `score-contact` job')
            ->assertSuccessful();
    }

    public function test_an_agent_is_told_to_read_the_prompt_and_carry_on(): void
    {
        PortCommand::$detectAgentUsing = fn () => 'Claude';

        $prompt = $this->app->storagePath('rosetta/port-score-contact-go.md');

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->expectsOutputToContain("Next, for Claude: read {$prompt} and carry out the port it describes.")
            ->doesntExpectOutputToContain('claude "$(cat ')
            ->assertSuccessful();

        $this->assertStringStartsWith('# Port the `score-contact` job from PHP to Go', file_get_contents($prompt));
    }

    public function test_it_warns_when_the_worker_would_never_see_the_job(): void
    {
        File::put("{$this->dir}/go/.env", "QUEUE_CONNECTION=database\nREDIS_DB=0\nREDIS_QUEUE=default\n");

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->expectsOutputToContain('The Go worker reads the "default" queue (REDIS_QUEUE), but the job goes to "go".')
            ->expectsOutputToContain('The Go app\'s QUEUE_CONNECTION is "database": set it to "redis"')
            ->expectsOutputToContain('The Go app uses Redis database 0 (REDIS_DB), but this app sends jobs to database 15.')
            ->assertSuccessful();
    }

    public function test_a_matching_app_gets_no_warnings(): void
    {
        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->doesntExpectOutputToContain('WARN')
            ->assertSuccessful();
    }

    public function test_a_matching_database_worker_ignores_redis_settings(): void
    {
        config(['rosetta.connection' => 'rosetta-database']);
        File::put("{$this->dir}/go/.env", "QUEUE_CONNECTION=database\nDB_QUEUE=go\nREDIS_QUEUE=other\nREDIS_DB=0\n");

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->doesntExpectOutputToContain('WARN')
            ->assertSuccessful();

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-go.md'));
        $this->assertStringContainsString('The Go app\'s worker reads it (`DB_QUEUE=go`', $prompt);
        $this->assertStringNotContainsString('REDIS_QUEUE', $prompt);
    }

    public function test_sqs_port_checks_the_sqs_queue_instead_of_redis(): void
    {
        config(['rosetta.connection' => 'rosetta-sqs']);
        File::put("{$this->dir}/go/.env", "QUEUE_CONNECTION=redis\nSQS_QUEUE=other\nREDIS_QUEUE=go\n");

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->expectsOutputToContain('The Go worker reads the "other" queue (SQS_QUEUE), but the job goes to "go".')
            ->expectsOutputToContain('set it to "sqs"')
            ->doesntExpectOutputToContain('REDIS_DB')
            ->assertSuccessful();

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-go.md'));
        $this->assertStringContainsString('`QUEUE_CONNECTION=sqs` and `SQS_QUEUE=go`', $prompt);
    }

    public function test_the_job_connection_overrides_rosetta_and_supplies_the_default_queue(): void
    {
        config(['queue.connections.shared' => ['driver' => 'rosetta-database', 'queue' => 'reports']]);
        File::put("{$this->dir}/rust/.env", "QUEUE_CONNECTION=redis\nDB_QUEUE=other\nREDIS_QUEUE=reports\n");

        $this->artisan('rosetta:port', ['job' => DatabaseReport::class, 'app' => "{$this->dir}/rust"])
            ->expectsOutputToContain('The Rust worker reads the "other" queue (DB_QUEUE), but the job goes to "reports".')
            ->expectsOutputToContain('The Rust app\'s QUEUE_CONNECTION is "redis": set it to "database"')
            ->doesntExpectOutputToContain('REDIS_DB')
            ->assertSuccessful();

        $prompt = File::get($this->app->storagePath('rosetta/port-database-report-rust.md'));
        $this->assertStringContainsString('**Queue:** `reports`', $prompt);
        $this->assertStringContainsString('`QUEUE_CONNECTION=database` and `DB_QUEUE=reports`', $prompt);
    }

    public function test_the_prompt_checks_the_laravel_default_connection_when_rosetta_has_none(): void
    {
        config(['rosetta.connection' => null, 'queue.default' => 'rosetta-database']);

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/rust"])->assertSuccessful();

        $prompt = File::get($this->app->storagePath('rosetta/port-score-contact-rust.md'));
        $this->assertStringContainsString('Check that the Rust app\'s worker reads the `go` queue (`DB_QUEUE`', $prompt);
        $this->assertStringNotContainsString('REDIS_QUEUE', $prompt);
    }

    public function test_redis_checks_use_the_selected_connections_database(): void
    {
        config([
            'rosetta.connection' => 'custom',
            'queue.connections.custom' => ['driver' => 'rosetta-redis', 'connection' => 'workers'],
            'database.redis.workers.database' => 8,
        ]);

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => "{$this->dir}/go"])
            ->expectsOutputToContain('The Go app uses Redis database 15 (REDIS_DB), but this app sends jobs to database 8.')
            ->assertSuccessful();
    }

    public function test_zero_limits_are_rejected_before_any_port_files_are_written(): void
    {
        $this->usePhpApp('');
        $registry = File::get("{$this->dir}/go/jobs/jobs.go");

        foreach (['go', 'rust'] as $language) {
            foreach ([
                UnlimitedAttempts::class => '$tries = 0. PHP allows unlimited attempts',
                NoTimeout::class => '$timeout = 0. PHP disables the timeout',
                ZeroErrors::class => 'MAX_ERRORS = 0. PHP fails on the first exception',
            ] as $class => $reason) {
                $this->artisan('rosetta:port', ['job' => $class, 'app' => "{$this->dir}/{$language}", '--parity-test' => true, '--force' => true])
                    ->expectsOutputToContain($reason)
                    ->expectsOutputToContain('Set a positive value in PHP')
                    ->assertFailed();
                $this->assertFileDoesNotExist($this->app->storagePath("rosetta/port-{$class::jobName()}-{$language}.md"));
            }
        }

        $this->assertSame($registry, File::get("{$this->dir}/go/jobs/jobs.go"));
        $this->assertCount(1, File::files("{$this->dir}/go/jobs"));
        $this->assertSame([], File::files("{$this->dir}/rust/src/jobs"));
        $this->assertCount(1, File::allFiles("{$this->dir}/php"));
    }

    public function test_zero_retry_window_is_rejected_only_where_it_expires_immediately(): void
    {
        $this->artisan('rosetta:port', ['job' => ZeroWindow::class, 'app' => "{$this->dir}/rust"])
            ->expectsOutputToContain('RETRY_FOR = 0')
            ->assertFailed();
        $this->assertSame([], File::files("{$this->dir}/rust/src/jobs"));

        $this->artisan('rosetta:port', ['job' => ZeroWindow::class, 'app' => "{$this->dir}/go"])->assertSuccessful();
        $this->assertStringContainsString('Backoff: []time.Duration{0}, RetryFor: 0', File::get("{$this->dir}/go/jobs/zero_window.go"));
    }

    public function test_it_refuses_jobs_that_are_not_portable_and_apps_it_does_not_know(): void
    {
        $this->artisan('rosetta:port', ['job' => ProcessThingHandler::class, 'app' => "{$this->dir}/go"])
            ->expectsOutputToContain('isn\'t a portable job yet')
            ->assertFailed();

        $this->artisan('rosetta:port', ['job' => ScoreContact::class, 'app' => $this->dir])
            ->expectsOutputToContain('isn\'t a Laravel Go app')
            ->assertFailed();
    }

    private function usePhpApp(string $suites): void
    {
        File::ensureDirectoryExists("{$this->dir}/php");
        File::put("{$this->dir}/php/phpunit.xml", "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phpunit bootstrap=\"vendor/autoload.php\"><testsuites>{$suites}</testsuites><php><env name=\"APP_ENV\" value=\"testing\"/></php></phpunit>\n");
        $this->app->setBasePath("{$this->dir}/php");
    }

    private function lint(string $code): int
    {
        $file = tempnam(sys_get_temp_dir(), 'lint');
        file_put_contents($file, $code);
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1', $output, $status);
        unlink($file);

        return $status;
    }
}

class UnlimitedAttempts implements PortableJob
{
    use Portable;

    public int $tries = 0;
}

class DatabaseReport implements PortableJob
{
    use Portable;

    public const CONNECTION = 'shared';

    public function handle(): void {}
}

class NoTimeout implements PortableJob
{
    use Portable;

    public int $timeout = 0;
}

class ZeroErrors implements PortableJob
{
    use Portable;

    public const MAX_ERRORS = 0;
}

class ZeroWindow implements PortableJob
{
    use Portable;

    public const RETRY_FOR = 0;

    public int $backoff = 0;
}
