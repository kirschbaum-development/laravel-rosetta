<?php

namespace Rosetta\Porting;

use BackedEnum;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Str;
use Rosetta\Contracts\PortableData;
use Rosetta\Support\PayloadMapper;

/**
 * The parity test `rosetta:port --parity-test` writes: a PHPUnit test that
 * runs a job's PHP implementation and the Go or Rust port, for the person or
 * agent doing the port to complete. Until its TODOs are filled in, it fails.
 *
 * It also writes phpunit.parity.xml, a PHPUnit configuration with only the
 * parity tests, so `php artisan test` never needs Go, Rust, or their
 * services.
 */
final class ParityTest
{
    public function __construct(
        private readonly JobSource $job,
        private readonly TargetApp $app,
        private readonly string $basePath,
    ) {}

    public function path(): string
    {
        return "{$this->basePath}/tests/Parity/{$this->job->shortName()}ParityTest.php";
    }

    public function configPath(): string
    {
        return "{$this->basePath}/phpunit.parity.xml";
    }

    /**
     * The environment variable that can name a prebuilt worker binary, such
     * as ROSETTA_WORKER_GO for an app in "../go".
     */
    public function binaryVariable(): string
    {
        return 'ROSETTA_WORKER_'.strtoupper(Str::snake(Str::camel(basename($this->app->path))));
    }

    /**
     * Write the test, unless it exists: a completed test is never overwritten.
     */
    public function writeTest(): bool
    {
        if (is_file($this->path())) {
            return false;
        }

        if (! is_dir(dirname($this->path()))) {
            mkdir(dirname($this->path()), 0755, true);
        }

        file_put_contents($this->path(), $this->test());

        return true;
    }

    /**
     * Write phpunit.parity.xml from the app's phpunit.xml, unless it exists.
     */
    public function writeConfig(): bool
    {
        if (is_file($this->configPath())) {
            return false;
        }

        file_put_contents($this->configPath(), $this->config());

        return true;
    }

    /**
     * Whether the app's default PHPUnit configuration would also run the
     * parity tests, such as when it runs every test under tests/.
     */
    public function defaultSuiteIncludesParity(): bool
    {
        $config = "{$this->basePath}/phpunit.xml";

        if (! is_file($config)) {
            return false;
        }

        $document = new DOMDocument;

        if (! @$document->load($config)) {
            return false;
        }

        foreach ($document->getElementsByTagName('directory') as $directory) {
            if ($directory->parentNode?->nodeName === 'testsuite' && in_array(rtrim(trim($directory->textContent), '/'), ['tests', './tests', 'tests/Parity', './tests/Parity'], true)) {
                return true;
            }
        }

        return false;
    }

    public function test(): string
    {
        $class = $this->job->shortName();
        $label = $this->app->label();
        $factory = $this->app->language;
        $appPath = $this->relativePath($this->app->path);
        $arguments = $this->arguments();
        $workerTimeout = max(120, ($this->job->policy['timeout'] ?? 60) + 30);
        $connections = $this->job->connections === []
            ? '/* TODO: the PHP database connections the job uses */'
            : implode(', ', array_map(fn (string $name) => "'{$name}'", array_keys($this->job->connections)));
        $environment = $this->job->connections === []
            ? "                // 'DATABASE_URL' => 'postgres://postgres@127.0.0.1/app_test',"
            : implode("\n", array_map(
                fn (string $name) => "                // '".strtoupper($name)."_DATABASE_URL' => 'postgres://postgres@127.0.0.1/{$name}_test',",
                array_keys($this->job->connections),
            ));

        return <<<PHP
        <?php

        namespace Tests\\Parity;

        use {$this->job->class};
        use Rosetta\\Testing\\ForeignWorker;
        use Rosetta\\Testing\\PhpWorker;
        use Tests\\TestCase;

        /**
         * Checks that the {$label} app's {$class} has the same effects as the PHP
         * implementation, the job's handle(), on the same data.
         *
         * Written by `php artisan rosetta:port --parity-test`: fill in the TODOs. Run it
         * with `vendor/bin/phpunit -c phpunit.parity.xml`.
         *
         * The {$label} worker is another process: commit the rows it reads (no
         * RefreshDatabase or DatabaseTransactions), and use test databases only.
         */
        class {$class}ParityTest extends TestCase
        {
            public function test_{$factory}_has_the_same_effects_as_php(): void
            {
                \$this->fail('This parity test is a skeleton: fill in its TODOs, then delete this line.');

                // TODO: Arrange the data the job reads, committed, in test databases.
                //       Include at least one case whose right answer you know, so the
                //       test can't pass with both versions equally wrong.

                // The PHP implementation, the job's handle(), as a worker would run it.
                PhpWorker::run(new {$class}({$arguments}))->assertSucceeded();

                // TODO: Read back what the PHP run wrote. Then reset the data, or give
                //       the {$label} run inputs of its own.

                \$this->worker()->run(new {$class}({$arguments}))->assertSucceeded();

                // TODO: Read back what the {$label} run wrote, and compare it with the PHP
                //       run: ignore only values that may differ between runs, such as
                //       generated IDs and durations. Then assert the known answer.
            }

            private function worker(): ForeignWorker
            {
                return ForeignWorker::{$factory}(base_path('{$appPath}'))
                    // In CI, a prebuilt worker; locally, the app is built when needed.
                    ->usingBinary(env('{$this->binaryVariable()}'))
                    // TODO: Point this portable Redis connection at a test instance.
                    ->connection('rosetta')
                    ->timeout({$workerTimeout})
                    ->environment([
                        // TODO: Each database and service the job uses, under the names the
                        //       {$label} app reads, pointing at test instances. For example:
        {$environment}
                    ])
                    // The PHP connections the worker shares, checked for open transactions.
                    ->sharing({$connections});
            }
        }

        PHP;
    }

    public function config(): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        $source = "{$this->basePath}/phpunit.xml";

        if (! is_file($source) || ! @$document->load($source)) {
            $document->loadXML('<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd" bootstrap="vendor/autoload.php" colors="true"><php><env name="APP_ENV" value="testing"/></php></phpunit>');
        }

        $root = $document->documentElement;

        foreach (iterator_to_array($root->getElementsByTagName('testsuites')) as $suites) {
            $suites->parentNode?->removeChild($suites);
        }

        $suites = $document->createElement('testsuites');
        $suite = $suites->appendChild($document->createElement('testsuite'));
        assert($suite instanceof DOMElement);
        $suite->setAttribute('name', 'Parity');
        $suite->appendChild($document->createElement('directory', 'tests/Parity'));
        $root->insertBefore($suites, $root->firstChild);
        $root->insertBefore($document->createComment(' Parity tests: run with `vendor/bin/phpunit -c phpunit.parity.xml`. They need the Go or Rust toolchain (or a prebuilt worker), Redis, and test databases, so the default phpunit.xml leaves them out. Point every database below at a test database. '), $suites);

        return (string) $document->saveXML();
    }

    /**
     * Example constructor arguments for the job's required parameters.
     */
    private function arguments(): string
    {
        $arguments = [];

        foreach ($this->job->fields as $field) {
            if (! $field['optional']) {
                $arguments[] = "{$field['name']}: ".self::example($field).' /* TODO */';
            }
        }

        return implode(', ', $arguments);
    }

    /**
     * @param  array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}  $field
     */
    private static function example(array $field): string
    {
        $type = $field['type'];

        return match (true) {
            $field['nullable'] => 'null',
            $type === 'int' => '1',
            $type === 'float' => '0.5',
            $type === 'string' => "'example'",
            $type === 'bool' => 'true',
            $type === 'array' => '[]',
            $type === null => 'null',
            is_subclass_of($type, BackedEnum::class) => '\\'.$type.'::'.$type::cases()[0]->name,
            is_a($type, DateTimeInterface::class, true) => 'now()',
            is_a($type, PortableData::class, true) => 'new \\'.$type.'('.implode(', ', array_map(
                fn (array $nested) => "{$nested['name']}: ".self::example($nested),
                array_filter(PayloadMapper::describe($type), fn (array $nested) => ! $nested['optional']),
            )).')',
            default => 'null',
        };
    }

    private function relativePath(string $target): string
    {
        $from = explode('/', trim((string) (realpath($this->basePath) ?: $this->basePath), '/'));
        $to = explode('/', trim((string) (realpath($target) ?: $target), '/'));

        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return implode('/', [...array_fill(0, count($from), '..'), ...$to]) ?: '.';
    }
}
