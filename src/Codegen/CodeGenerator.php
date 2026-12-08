<?php

namespace Rosetta\Codegen;

use Rosetta\Codegen\Generators\Generator;
use Rosetta\Codegen\Generators\GoGenerator;
use Rosetta\Codegen\Generators\PhpGenerator;
use Rosetta\Codegen\Generators\RustGenerator;
use Rosetta\Codegen\Generators\TypeScriptGenerator;
use Rosetta\Codegen\Schema\ContractSet;

/**
 * Generates every app's code from the contracts, or checks that the
 * committed code is up to date (for CI).
 */
final class CodeGenerator
{
    public function __construct(private readonly RosettaConfig $config) {}

    public static function fromFile(string $file): self
    {
        return new self(RosettaConfig::load($file));
    }

    public function contracts(): ContractSet
    {
        return (new ContractLoader($this->config))->load();
    }

    /**
     * Write the generated files.
     *
     * @return array{written: list<string>, unchanged: list<string>, scaffolded: list<string>, deleted: list<string>}
     */
    public function write(): array
    {
        $contracts = $this->contracts();
        $report = ['written' => [], 'unchanged' => [], 'scaffolded' => [], 'deleted' => []];

        foreach ($this->config->apps as $app) {
            $generator = $this->generator($app);
            $files = $generator->generate($contracts, $app, $this->config);
            $owned = [];

            foreach ($files as $file) {
                $relative = $this->config->relative($file->path);

                if (! $file->owned) {
                    if (! file_exists($file->path)) {
                        $this->put($file->path, $file->contents);
                        $report['scaffolded'][] = $relative;
                    }

                    continue;
                }

                $owned[] = $file->path;

                if (is_file($file->path) && file_get_contents($file->path) === $file->contents) {
                    $report['unchanged'][] = $relative;

                    continue;
                }

                $this->put($file->path, $file->contents);
                $report['written'][] = $relative;
            }

            foreach ($this->stale($generator, $app, $owned) as $path) {
                unlink($path);
                $report['deleted'][] = $this->config->relative($path);
            }
        }

        return $report;
    }

    /**
     * List the generated files that are missing, outdated, or stale.
     *
     * @return list<string>
     */
    public function check(): array
    {
        $contracts = $this->contracts();
        $problems = [];

        foreach ($this->config->apps as $app) {
            $generator = $this->generator($app);
            $owned = [];

            foreach ($generator->generate($contracts, $app, $this->config) as $file) {
                if (! $file->owned) {
                    continue;
                }

                $owned[] = $file->path;
                $relative = $this->config->relative($file->path);

                if (! is_file($file->path)) {
                    $problems[] = "{$relative} is missing";
                } elseif (file_get_contents($file->path) !== $file->contents) {
                    $problems[] = "{$relative} is out of date";
                }
            }

            foreach ($this->stale($generator, $app, $owned) as $path) {
                $problems[] = $this->config->relative($path).' belongs to a contract that no longer exists';
            }
        }

        return $problems;
    }

    public function config(): RosettaConfig
    {
        return $this->config;
    }

    private function generator(AppTarget $app): Generator
    {
        return match ($app->language) {
            'php' => new PhpGenerator,
            'go' => new GoGenerator,
            'rust' => new RustGenerator,
            'typescript' => new TypeScriptGenerator,
        };
    }

    /**
     * Generated files left behind in owned directories by removed contracts.
     *
     * @param  list<string>  $owned
     * @return list<string>
     */
    private function stale(Generator $generator, AppTarget $app, array $owned): array
    {
        $stale = [];

        foreach ($generator->ownedDirectories($app) as $directory) {
            foreach (glob($directory.'/*') ?: [] as $path) {
                if (is_file($path) && ! in_array($path, $owned, true) && str_contains((string) file_get_contents($path, length: 512), GeneratedFile::MARKER)) {
                    $stale[] = $path;
                }
            }
        }

        return $stale;
    }

    private function put(string $path, string $contents): void
    {
        if (! is_dir($directory = dirname($path))) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($path, $contents);
    }
}
