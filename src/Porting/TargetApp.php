<?php

namespace Rosetta\Porting;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Rosetta\Codegen\Naming;
use Rosetta\Contracts\PortableData;
use Rosetta\Support\PayloadMapper;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The Laravel Go or Laravel Rust app a job moves to: where its job file goes,
 * what that file starts with, and how the app registers jobs.
 */
final class TargetApp
{
    /**
     * @param  'go'|'rust'  $language
     */
    public function __construct(
        public readonly string $path,
        public readonly string $language,
        public readonly ?string $framework,
    ) {}

    /**
     * @throws InvalidArgumentException when the path isn't a Laravel Go or Rust app
     */
    public static function at(string $path): self
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);

        if (is_file("{$path}/go.mod")) {
            preg_match('/go\.laravel\.com\s+(v[^\s]+)/', (string) file_get_contents("{$path}/go.mod"), $version);

            return new self($path, 'go', isset($version[1]) ? "go.laravel.com {$version[1]}" : null);
        }

        if (is_file("{$path}/Cargo.toml")) {
            preg_match('/^laravel-rust\s*=\s*(?:"([^"]+)"|\{[^}]*version\s*=\s*"([^"]+)")/m', (string) file_get_contents("{$path}/Cargo.toml"), $version);
            $version = ($version[1] ?? '') ?: ($version[2] ?? '');

            return new self($path, 'rust', $version !== '' ? "laravel-rust {$version}" : null);
        }

        throw new InvalidArgumentException("[{$path}] isn't a Laravel Go app (no go.mod) or a Laravel Rust app (no Cargo.toml).");
    }

    public function label(): string
    {
        return $this->language === 'go' ? 'Go' : 'Rust';
    }

    public function jobFile(JobSource $job): string
    {
        $file = Str::snake($job->shortName());

        return $this->language === 'go' ? "{$this->path}/jobs/{$file}.go" : "{$this->path}/src/jobs/{$file}.rs";
    }

    /**
     * The file registering jobs with the app: jobs.All in Go, the jobs module in Rust.
     */
    public function registryFile(): string
    {
        return $this->language === 'go' ? "{$this->path}/jobs/jobs.go" : "{$this->path}/src/jobs/mod.rs";
    }

    /**
     * The queue this app's worker reads, from REDIS_QUEUE in its .env.
     */
    public function workerQueue(): ?string
    {
        return $this->env('REDIS_QUEUE');
    }

    public function hasEnv(): bool
    {
        return is_file("{$this->path}/.env");
    }

    /**
     * A value from the app's .env file, or null when it isn't set there.
     */
    public function env(string $key): ?string
    {
        if (! is_file("{$this->path}/.env")) {
            return null;
        }

        return preg_match('/^'.preg_quote($key, '/').'=["\']?([^"\'\s#]*)/m', (string) file_get_contents("{$this->path}/.env"), $match) ? $match[1] : null;
    }

    /**
     * Write the job file: the struct and name that must match the PHP class,
     * and a handler that fails until the logic is ported.
     */
    public function writeStub(JobSource $job): void
    {
        $file = $this->jobFile($job);

        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }

        file_put_contents($file, $this->language === 'go' ? $this->goStub($job) : $this->rustStub($job));

        if ($this->language === 'go' && ($gofmt = (new ExecutableFinder)->find('gofmt')) !== null) {
            (new Process([$gofmt, '-w', $file]))->run();
        }
    }

    /**
     * Add the job to the app's registry. Returns false when the registry
     * doesn't have the expected shape, so the job must be registered by hand.
     */
    public function register(JobSource $job): bool
    {
        $file = $this->registryFile();
        $name = $job->shortName();

        if ($this->language === 'rust') {
            $module = Str::snake($name);
            $contents = is_file($file) ? (string) file_get_contents($file) : '';

            if (! preg_match('/^pub mod '.preg_quote($module, '/').';$/m', $contents)) {
                file_put_contents($file, ltrim(rtrim($contents)."\n\npub mod {$module};\n"));
            }

            return $this->declareRustModule('jobs');
        }

        if (! is_file($file)) {
            return false;
        }

        $contents = (string) file_get_contents($file);

        if (str_contains($contents, "{$name}{}")) {
            return true;
        }

        $updated = preg_replace('/var All = \[\]any\{\s*\}/', "var All = []any{\n\t{$name}{},\n}", $contents, 1, $count);

        if ($count === 0) {
            $updated = preg_replace('/(var All = \[\]any\{\n)/', "$1\t{$name}{},\n", $contents, 1, $count);
        }

        if ($count === 0) {
            return false;
        }

        file_put_contents($file, $updated);

        return true;
    }

    /**
     * Declare `pub mod {$module};` in the crate root (src/lib.rs, or src/main.rs),
     * in alphabetical order, as rustfmt keeps module declarations.
     */
    private function declareRustModule(string $module): bool
    {
        $root = is_file("{$this->path}/src/lib.rs") ? "{$this->path}/src/lib.rs" : "{$this->path}/src/main.rs";

        if (! is_file($root)) {
            return false;
        }

        $lines = explode("\n", (string) file_get_contents($root));
        $after = null;
        $first = null;

        foreach ($lines as $i => $line) {
            if (! preg_match('/^(?:pub(?:\(crate\))? )?mod (\w+);$/', $line, $match)) {
                continue;
            }

            if ($match[1] === $module) {
                return true;
            }

            $first ??= $i;

            if (strcmp($match[1], $module) < 0) {
                $after = $i;
            }
        }

        $at = $after !== null ? $after + 1 : ($first ?? count($lines));
        array_splice($lines, $at, 0, ["pub mod {$module};"]);
        file_put_contents($root, implode("\n", $lines));

        return true;
    }

    /**
     * Commands that check the ported code.
     *
     * @return list<string>
     */
    public function checks(): array
    {
        return $this->language === 'go'
            ? ['go vet ./...', 'go build ./...']
            : ['cargo clippy', 'cargo build'];
    }

    private function goStub(JobSource $job): string
    {
        $name = $job->shortName();
        $imports = ['"context"', '"errors"'];
        $types = [];
        $struct = $this->goStruct($name, $job->fields, $types, $imports);
        $options = $this->goOptions($job, $imports);
        $imports = array_values(array_unique($imports));
        sort($imports);
        // The standard library first, then modules, as goimports groups them.
        $std = array_filter($imports, fn (string $import) => ! str_contains($import, '.'));
        $modules = array_diff($imports, $std);
        $importList = implode("\n", $std).($modules === [] ? '' : "\n\n".implode("\n", $modules));
        $nested = implode('', array_map(fn (string $type) => "\n{$type}\n", $types));

        return <<<GO
        package jobs

        import (
        \t{$this->indent($importList, "\t")}
        )

        // {$name} is the PHP app's {$job->class}.
        // Its fields, their json tags and its JobName must match the PHP class:
        // they're how the two apps agree on the job.
        {$struct}

        func ({$name}) JobName() string { return "{$job->name}" }
        {$options}
        func (j {$name}) Handle(ctx context.Context) error {
        \treturn errors.New("{$name}: not ported yet")
        }
        {$nested}
        GO;
    }

    /**
     * @param  list<array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}>  $fields
     * @param  list<string>  $types  nested structs, written after the job
     * @param  list<string>  $imports
     */
    private function goStruct(string $name, array $fields, array &$types, array &$imports): string
    {
        $lines = [];

        foreach ($fields as $field) {
            [$type, $comment] = $this->goType($field, $types, $imports);
            $lines[] = "\t".Naming::go($field['key'])." {$type} `json:\"{$field['key']}\"`".($comment !== '' ? " // {$comment}" : '');
        }

        return "type {$name} struct {\n".implode("\n", $lines).($lines === [] ? '' : "\n").'}';
    }

    /**
     * @param  array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}  $field
     * @param  list<string>  $types
     * @param  list<string>  $imports
     * @return array{0: string, 1: string}
     */
    private function goType(array $field, array &$types, array &$imports): array
    {
        $type = $field['type'];
        $comment = $field['optional'] && is_scalar($field['default']) ? 'PHP default: '.json_encode($field['default']) : '';

        $base = match (true) {
            $type === 'int' => 'int64',
            $type === 'float' => 'float64',
            $type === 'string' => 'string',
            $type === 'bool' => 'bool',
            $type === 'array', $type === null => 'any',
            is_subclass_of($type, BackedEnum::class) => is_int($type::cases()[0]->value ?? '') ? 'int64' : 'string',
            is_a($type, DateTimeInterface::class, true) => 'time.Time',
            default => class_basename($type),
        };

        if ($type !== null && is_subclass_of($type, BackedEnum::class)) {
            $comment = 'one of '.implode(', ', array_map(fn (BackedEnum $case) => json_encode($case->value), $type::cases()));
        } elseif ($base === 'time.Time') {
            $imports[] = '"time"';
        } elseif ($type !== null && is_a($type, PortableData::class, true)) {
            $struct = $this->goStruct($base, PayloadMapper::describe($type), $types, $imports);

            if (! in_array($struct, $types, true)) {
                $types[] = $struct;
            }
        } elseif ($type === 'array') {
            $comment = 'a PHP array: give it a precise type';
        }

        return [$field['nullable'] && $base !== 'any' ? "*{$base}" : $base, $comment];
    }

    private function rustStub(JobSource $job): string
    {
        $name = $job->shortName();
        $types = [];
        $struct = $this->rustStruct($name, $job->fields, $types, '#[derive(Debug, Clone, Queueable)]');
        $nested = implode('', array_map(fn (string $type) => "\n{$type}\n", $types));

        return <<<RUST
        use laravel::queue::{Queueable, job};

        /// The PHP app's `{$job->class}`.
        /// Its fields and its job name must match the PHP class: they're how the two
        /// apps agree on the job.
        {$struct}

        #[job({$this->rustOptions($job)})]
        impl {$name} {
            async fn handle(self) -> laravel::Result<()> {
                Err(laravel::Error::msg("{$name}: not ported yet"))
            }
        }
        {$nested}
        RUST;
    }

    /**
     * @param  list<array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}>  $fields
     * @param  list<string>  $types
     */
    private function rustStruct(string $name, array $fields, array &$types, string $derive): string
    {
        $lines = [];

        foreach ($fields as $field) {
            $type = $field['type'];

            $base = match (true) {
                $type === 'int' => 'i64',
                $type === 'float' => 'f64',
                $type === 'string' => 'String',
                $type === 'bool' => 'bool',
                $type === 'array', $type === null => 'serde_json::Value',
                is_subclass_of($type, BackedEnum::class) => is_int($type::cases()[0]->value ?? '') ? 'i64' : 'String',
                is_a($type, DateTimeInterface::class, true) => 'laravel::time::Timestamp',
                default => class_basename($type),
            };

            if ($type !== null && is_a($type, PortableData::class, true)) {
                $nested = $this->rustStruct($base, PayloadMapper::describe($type), $types, '#[derive(Debug, Clone, PartialEq, serde::Serialize, serde::Deserialize)]');

                if (! in_array($nested, $types, true)) {
                    $types[] = $nested;
                }
            }

            if ($type !== null && is_subclass_of($type, BackedEnum::class)) {
                $lines[] = '    /// One of '.implode(', ', array_map(fn (BackedEnum $case) => '`'.json_encode($case->value).'`', $type::cases())).'.';
            }

            $optional = $field['nullable'] && $base !== 'serde_json::Value';
            $lines[] = '    pub '.Naming::rustField($field['key']).': '.($optional ? "Option<{$base}>" : $base).',';
        }

        return "{$derive}\npub struct {$name} {\n".implode("\n", $lines).($lines === [] ? '' : "\n").'}';
    }

    /**
     * JobOptions with the PHP job's retry policy, or nothing when it has none.
     *
     * @param  list<string>  $imports
     */
    private function goOptions(JobSource $job, array &$imports): string
    {
        $options = [];
        $policy = $job->policy;

        if (isset($policy['tries'])) {
            $options[] = "Tries: {$policy['tries']}";
        }

        if (isset($policy['backoff'])) {
            $options[] = 'Backoff: []time.Duration{'.implode(', ', array_map($this->goDuration(...), $policy['backoff'])).'}';
        }

        if (isset($policy['timeout'])) {
            $options[] = 'Timeout: '.$this->goDuration($policy['timeout']);
        }

        if (isset($policy['maxExceptions'])) {
            $options[] = "MaxErrors: {$policy['maxExceptions']}";
        }

        if ($options === []) {
            return '';
        }

        $imports[] = '"go.laravel.com/queue"';

        if (isset($policy['backoff']) || isset($policy['timeout'])) {
            $imports[] = '"time"';
        }

        $name = $job->shortName();

        $properties = implode(', ', array_map(fn (string $name) => '$'.$name, array_keys($policy)));

        return "\n// JobOptions is the PHP job's retry policy ({$properties}).\nfunc ({$name}) JobOptions() queue.Options {\n\treturn queue.Options{".implode(', ', $options)."}\n}\n";
    }

    private function goDuration(int $seconds): string
    {
        return match (true) {
            $seconds === 0 => '0',
            $seconds % 3600 === 0 => ($seconds / 3600).' * time.Hour',
            $seconds % 60 === 0 => ($seconds / 60).' * time.Minute',
            default => "{$seconds} * time.Second",
        };
    }

    /**
     * The #[job(...)] options: the name, and the PHP job's retry policy.
     */
    private function rustOptions(JobSource $job): string
    {
        $options = ["name = \"{$job->name}\""];
        $policy = $job->policy;

        if (isset($policy['tries'])) {
            $options[] = "tries = {$policy['tries']}";
        }

        if (isset($policy['maxExceptions'])) {
            $options[] = "max_errors = {$policy['maxExceptions']}";
        }

        if (isset($policy['backoff'])) {
            $options[] = 'backoff = ['.implode(', ', array_map($this->rustSpan(...), $policy['backoff'])).']';
        }

        if (isset($policy['timeout'])) {
            $options[] = 'timeout = '.$this->rustSpan($policy['timeout']);
        }

        return implode(', ', $options);
    }

    private function rustSpan(int $seconds): string
    {
        return match (true) {
            $seconds > 0 && $seconds % 3600 === 0 => ($seconds / 3600).'.hours()',
            $seconds > 0 && $seconds % 60 === 0 => ($seconds / 60).'.minutes()',
            default => "{$seconds}.seconds()",
        };
    }

    private function indent(string $text, string $prefix): string
    {
        return str_replace("\n", "\n{$prefix}", $text);
    }
}
