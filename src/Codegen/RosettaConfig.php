<?php

namespace Rosetta\Codegen;

use Rosetta\Codegen\Exceptions\ContractException;

/**
 * The monorepo's rosetta.json:
 *
 *   {
 *     "contracts": "contracts",
 *     "apps": {
 *       "php":  {"language": "php",  "path": "apps/php/app/Rosetta", "namespace": "App\\Rosetta"},
 *       "go":   {"language": "go",   "path": "apps/go/jobs", "package": "jobs"},
 *       "rust": {"language": "rust", "path": "apps/rust/src/jobs", "module": "crate::jobs"},
 *       "web":  {"language": "typescript", "path": "apps/php/resources/js/types/rosetta.ts"}
 *     }
 *   }
 */
final class RosettaConfig
{
    public const LANGUAGES = ['php', 'go', 'rust', 'typescript'];

    /**
     * @param  array<string, AppTarget>  $apps
     */
    public function __construct(
        public readonly string $root,
        public readonly string $contracts,
        public readonly array $apps,
    ) {}

    public static function load(string $file): self
    {
        if (! is_file($file)) {
            throw new ContractException("The rosetta config file [{$file}] doesn't exist.");
        }

        $config = json_decode((string) file_get_contents($file), true);

        if (! is_array($config)) {
            throw new ContractException("The rosetta config file [{$file}] isn't valid JSON.");
        }

        $root = dirname((string) realpath($file));
        $apps = [];

        foreach ($config['apps'] ?? [] as $name => $app) {
            $language = $app['language'] ?? null;

            if (! in_array($language, self::LANGUAGES, true)) {
                throw new ContractException(sprintf(
                    'The app "%s" in [%s] has the language %s; use one of %s.',
                    $name, $file, json_encode($language), implode(', ', self::LANGUAGES),
                ));
            }

            if (! isset($app['path']) || ! is_string($app['path'])) {
                throw new ContractException("The app \"{$name}\" in [{$file}] has no \"path\".");
            }

            $apps[$name] = new AppTarget($name, $language, $root.'/'.ltrim($app['path'], '/'), $app);
        }

        if ($apps === []) {
            throw new ContractException("The rosetta config file [{$file}] lists no apps.");
        }

        return new self($root, $root.'/'.ltrim($config['contracts'] ?? 'contracts', '/'), $apps);
    }

    /**
     * Find rosetta.json in $directory or any of its parents.
     */
    public static function find(string $directory): ?string
    {
        $directory = realpath($directory) ?: $directory;

        while (true) {
            if (is_file($candidate = $directory.'/rosetta.json')) {
                return $candidate;
            }

            $parent = dirname($directory);

            if ($parent === $directory) {
                return null;
            }

            $directory = $parent;
        }
    }

    public function relative(string $path): string
    {
        return str_starts_with($path, $this->root.'/') ? substr($path, strlen($this->root) + 1) : $path;
    }
}
