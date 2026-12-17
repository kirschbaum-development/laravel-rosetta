<?php

namespace Rosetta\Tests;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Rosetta\Codegen\CodeGenerator;
use Rosetta\Codegen\Exceptions\ContractException;
use Rosetta\Exceptions\InvalidPayloadException;

class CodegenTest extends BaseTestCase
{
    protected string $root;

    protected static int $loaded = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/rosetta-codegen-'.bin2hex(random_bytes(4));
        (new Filesystem)->copyDirectory(__DIR__.'/Fixtures/contracts', $this->root.'/contracts');
        $this->config();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function config(array $overrides = [], string $namespace = 'RosettaGenerated\\App'): CodeGenerator
    {
        file_put_contents($this->root.'/rosetta.json', json_encode(array_replace_recursive([
            'contracts' => 'contracts',
            'apps' => [
                'php' => ['language' => 'php', 'path' => 'php/app/Rosetta', 'namespace' => $namespace],
                'go' => ['language' => 'go', 'path' => 'go/jobs', 'package' => 'jobs'],
                'rust' => ['language' => 'rust', 'path' => 'rust/src/jobs', 'module' => 'crate::jobs'],
                'ts' => ['language' => 'typescript', 'path' => 'types/rosetta.ts'],
            ],
        ], $overrides)));

        return CodeGenerator::fromFile($this->root.'/rosetta.json');
    }

    public function test_it_generates_every_language_and_handler_stubs_once(): void
    {
        $report = $this->config()->write();

        $this->assertContains('php/app/Rosetta/Jobs/ProcessPodcast.php', $report['written']);
        $this->assertContains('php/app/Rosetta/Types/Language.php', $report['written']);
        $this->assertContains('php/app/Rosetta/Manifest.php', $report['written']);
        $this->assertContains('go/jobs/rosetta.gen.go', $report['written']);
        $this->assertContains('rust/src/jobs/rosetta.rs', $report['written']);
        $this->assertContains('types/rosetta.ts', $report['written']);

        $this->assertSame([
            'php/app/Rosetta/Handlers/SendWelcomeEmailHandler.php',
            'go/jobs/process_podcast.go',
            'rust/src/jobs/mod.rs',
            'rust/src/jobs/handlers/generate_invoice.rs',
        ], $report['scaffolded']);

        file_put_contents($this->root.'/go/jobs/process_podcast.go', '// mine');
        $again = $this->config()->write();

        $this->assertSame([], $again['written']);
        $this->assertSame([], $again['scaffolded']);
        $this->assertSame('// mine', file_get_contents($this->root.'/go/jobs/process_podcast.go'), 'handlers are never overwritten');
    }

    public function test_generated_php_is_valid_and_lints(): void
    {
        $this->config()->write();

        foreach (glob($this->root.'/php/app/Rosetta/*/*.php') as $file) {
            exec('php -l '.escapeshellarg($file).' 2>&1', $output, $status);
            $this->assertSame(0, $status, implode("\n", $output));
        }
    }

    public function test_generated_php_reads_and_writes_go_and_rust_payloads(): void
    {
        $namespace = 'RosettaGenerated\\Run'.(++static::$loaded);
        $this->config(namespace: $namespace)->write();

        spl_autoload_register(function (string $class) use ($namespace) {
            if (str_starts_with($class, $namespace.'\\')) {
                require $this->root.'/php/app/Rosetta/'.str_replace('\\', '/', substr($class, strlen($namespace) + 1)).'.php';
            }
        });

        $classes = [
            'podcasts.process' => "{$namespace}\\Jobs\\ProcessPodcast",
            'invoices.generate' => "{$namespace}\\Jobs\\GenerateInvoice",
            'users.welcome' => "{$namespace}\\Jobs\\SendWelcomeEmail",
        ];

        foreach (glob(__DIR__.'/Fixtures/payloads/*.json') as $file) {
            $payload = json_decode(file_get_contents($file), true);
            $job = $classes[$payload['job']]::fromPayload($payload['data']);

            $this->assertEquals(
                $this->normalize($payload['data']),
                $this->normalize($job->toPayload()),
                basename($file).' survives PHP unchanged',
            );
        }

        // The manifest lists only the jobs this app consumes.
        $manifest = "{$namespace}\\Manifest";
        $this->assertSame('php', $manifest::APP);
        $this->assertSame([$classes['users.welcome'] => "{$namespace}\\Handlers\\SendWelcomeEmailHandler"], $manifest::HANDLERS);

        // A job carries its route, and its retry policy when consumed here.
        $consumed = new \ReflectionClass($classes['users.welcome']);
        $this->assertSame(['NAME' => 'users.welcome', 'QUEUE' => 'php', 'TRIES' => 3, 'TIMEOUT' => 30, 'BACKOFF' => [5]], $consumed->getConstants());

        $elsewhere = new \ReflectionClass($classes['podcasts.process']);
        $this->assertSame(['NAME' => 'podcasts.process', 'QUEUE' => 'go'], $elsewhere->getConstants());

        $this->expectException(InvalidPayloadException::class);
        $this->expectExceptionMessage('"requested_by.name" is required');

        $classes['podcasts.process']::fromPayload(['podcast_id' => 1, 'language' => 'en', 'priority' => 'low', 'tags' => [], 'requested_by' => ['id' => 1], 'source' => 'x']);
    }

    public function test_generated_go_is_gofmt_clean(): void
    {
        if (! $this->which('gofmt')) {
            $this->markTestSkipped('gofmt is not installed.');
        }

        $this->config()->write();
        exec('gofmt -l '.escapeshellarg($this->root.'/go/jobs/rosetta.gen.go').' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame([], $output, 'gofmt would reformat the generated file');
    }

    public function test_generated_go_carries_names_tags_routing_and_retry_policy(): void
    {
        $this->config()->write();
        $go = file_get_contents($this->root.'/go/jobs/rosetta.gen.go');

        $this->assertStringContainsString('PodcastID   int64                  `json:"podcast_id"`', $go);
        $this->assertStringContainsString('RequestedAt *time.Time             `json:"requested_at"`', $go);
        $this->assertStringContainsString('func (ProcessPodcast) JobName() string { return "podcasts.process" }', $go);
        $this->assertStringContainsString('return queue.Options{Queue: "go", Tries: 3, Backoff: []time.Duration{5 * time.Second, 30 * time.Second}, Timeout: 2 * time.Minute}', $go);
        $this->assertStringContainsString('return queue.Options{Queue: "php"}', $go, 'jobs consumed elsewhere only carry their route');
        $this->assertStringContainsString('return queue.Fail(errors.New(', $go);
        $this->assertStringContainsString('LanguagePtBr Language = "pt-BR"', $go);
    }

    public function test_generated_rust_carries_names_routing_and_retry_policy(): void
    {
        $this->config()->write();
        $rust = file_get_contents($this->root.'/rust/src/jobs/rosetta.rs');

        $this->assertStringContainsString('#[job(name = "invoices.generate", queue = "rust", tries = 5, backoff = [10.seconds(), 1.minutes(), 5.minutes()], timeout = 1.minutes())]', $rust);
        $this->assertStringContainsString('#[job(name = "users.welcome", queue = "php")]', $rust);
        $this->assertStringContainsString("    #[serde(default)]\n    pub requested_at: Option<laravel::time::Timestamp>,", $rust);
        $this->assertStringContainsString("    #[serde(rename = \"pt-BR\")]\n    PtBr,", $rust);
        $this->assertStringContainsString('crate::jobs::handlers::generate_invoice::handle(self, attempt).await', $rust);
    }

    public function test_check_reports_drift_and_stale_files(): void
    {
        $generator = $this->config();
        $this->assertNotEmpty($generator->check());

        $generator->write();
        $this->assertSame([], $generator->check());

        file_put_contents($this->root.'/go/jobs/rosetta.gen.go', '// edited');
        unlink($this->root.'/contracts/jobs/users.welcome.json');

        $problems = $generator->check();
        $this->assertContains('go/jobs/rosetta.gen.go is out of date', $problems);
        $this->assertContains('php/app/Rosetta/Jobs/SendWelcomeEmail.php belongs to a contract that no longer exists', $problems);

        $report = $generator->write();
        $this->assertContains('php/app/Rosetta/Jobs/SendWelcomeEmail.php', $report['deleted']);
        $this->assertFileExists($this->root.'/php/app/Rosetta/Handlers/SendWelcomeEmailHandler.php', 'handlers are yours, never deleted');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalid_contracts(): array
    {
        $base = ['job' => 'things.do', 'class' => 'DoThing', 'consumer' => 'go', 'data' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]];

        return [
            'class name in job' => [['job' => 'App\\Jobs\\DoThing'] + $base, 'needs a "job" name'],
            'unknown consumer' => [['consumer' => 'python'] + $base, 'needs a "consumer"'],
            'zero Rust tries' => [['consumer' => 'rust', 'options' => ['tries' => 0]] + $base, 'omit "tries"'],
            'zero Rust errors' => [['consumer' => 'rust', 'options' => ['max_errors' => 0]] + $base, 'omit "max_errors"'],
            'zero Rust timeout' => [['consumer' => 'rust', 'options' => ['timeout' => 0]] + $base, 'omit "timeout"'],
            'zero Rust retry window' => [['consumer' => 'rust', 'options' => ['retry_for' => 0]] + $base, 'omit "retry_for"'],
            'camelCase field' => [['data' => ['type' => 'object', 'properties' => ['thingId' => ['type' => 'integer']]]] + $base, 'must be snake_case'],
            'unknown ref' => [['data' => ['type' => 'object', 'properties' => ['x' => ['$ref' => '#/types/Nope']]]] + $base, '"Nope", which isn\'t defined'],
            'union type' => [['data' => ['type' => 'object', 'properties' => ['x' => ['oneOf' => []]]]] + $base, 'unsupported type'],
            'nullable type list' => [['data' => ['type' => 'object', 'properties' => ['x' => ['type' => ['string', 'null']]]]] + $base, 'leave it out of "required"'],
            'map object' => [['data' => ['type' => 'object', 'properties' => ['x' => ['type' => 'object']]]] + $base, 'maps aren\'t supported'],
            'required unknown field' => [['data' => ['type' => 'object', 'required' => ['y'], 'properties' => ['x' => ['type' => 'string']]]] + $base, 'requires "y"'],
            'clashing type name' => [['class' => 'Language'] + $base, '"Language" is used twice'],
        ];
    }

    /**
     * @param  array<string, mixed>  $contract
     */
    #[DataProvider('invalid_contracts')]
    public function test_invalid_contracts_are_explained(array $contract, string $message): void
    {
        file_put_contents($this->root.'/contracts/jobs/things.do.json', json_encode($contract));

        $this->expectException(ContractException::class);
        $this->expectExceptionMessage($message);

        $this->config()->contracts();
    }

    protected function normalize(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $value)) {
            return (new \DateTimeImmutable(preg_replace('/(\.\d{6})\d+/', '$1', $value)))->format('U.u');
        }

        return is_array($value) ? array_map($this->normalize(...), $value) : $value;
    }

    protected function which(string $binary): bool
    {
        exec('command -v '.escapeshellarg($binary), $output, $status);

        return $status === 0;
    }
}
