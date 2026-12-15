<?php

namespace Rosetta\Porting;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use PhpToken;
use ReflectionClass;
use Rosetta\Contracts\PortableData;
use Rosetta\Contracts\PortableJob;
use Rosetta\JobDefinition;
use Rosetta\Registry;
use Rosetta\Support\Field;
use Rosetta\Support\PayloadMapper;
use Throwable;

/**
 * What rosetta:port knows about a portable PHP job: its wire fields, the app
 * code its handle() uses, and the database tables that code touches.
 */
final class JobSource
{
    /** Stop collecting source files past this many characters. */
    private const MAX_SOURCE = 150_000;

    /**
     * @param  class-string<PortableJob>  $class
     * @param  list<array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}>  $fields
     * @param  array<class-string, string>  $sources  class => file, the job first
     * @param  array<string, array<string, mixed>>  $connections  name => config, without secrets
     * @param  array<string, array{connection: string, columns: list<array{name: string, type: string, nullable: bool}>}>  $tables
     * @param  array{tries?: int, timeout?: int, backoff?: list<int>, maxExceptions?: int, retryFor?: int}  $policy
     */
    public function __construct(
        public readonly string $class,
        public readonly string $file,
        public readonly string $name,
        public readonly string $queue,
        public readonly array $fields,
        public readonly array $sources,
        public readonly bool $truncated,
        public readonly bool $handles,
        public readonly bool $fails,
        public readonly array $connections,
        public readonly array $tables,
        public readonly array $policy = [],
        public readonly ?string $queueDriver = null,
        public readonly ?string $redisDatabase = null,
    ) {}

    /**
     * @param  class-string<PortableJob>  $class
     * @param  string  $appPath  only classes under this path count as the app's code
     */
    public static function read(string $class, string $appPath): self
    {
        $reflection = new ReflectionClass($class);
        $definition = JobDefinition::fromClass($class);
        $registry = app(Registry::class);
        $route = $registry->find($definition->name) ?? $definition;
        $connection = $route->connection ?? config('rosetta.connection') ?? config('queue.default');
        $config = config("queue.connections.{$connection}");
        $driver = $config['driver'] ?? null;

        [$sources, $truncated] = self::sources($class, realpath($appPath) ?: $appPath);
        $code = implode("\n", array_map(fn (string $file) => (string) file_get_contents($file), $sources));
        [$connections, $tables] = self::database($code, array_keys($sources));

        return new self(
            class: $class,
            file: (string) $reflection->getFileName(),
            name: $definition->name,
            queue: $route->queue ?? $config['queue'] ?? $registry->app() ?? 'default',
            queueDriver: $driver,
            redisDatabase: $driver === 'rosetta-redis'
                ? (string) (config('database.redis.'.($config['connection'] ?? 'default').'.database') ?? '0')
                : null,
            fields: PayloadMapper::describe($class),
            sources: $sources,
            truncated: $truncated,
            handles: $reflection->hasMethod('handle') && $reflection->getMethod('handle')->class === $class,
            fails: $reflection->hasMethod('failed') && $reflection->getMethod('failed')->class === $class,
            connections: $connections,
            tables: $tables,
            policy: array_filter([
                'tries' => $definition->tries,
                'timeout' => $definition->timeout,
                'maxExceptions' => $definition->maxErrors,
                'backoff' => $definition->backoff,
                'retryFor' => $definition->retryFor,
            ], static fn ($value) => $value !== null && $value !== []),
        );
    }

    /** @return list<string> */
    public function policyNames(): array
    {
        $names = [];

        foreach (array_keys($this->policy) as $name) {
            $constant = match ($name) {
                'retryFor' => 'RETRY_FOR',
                'maxExceptions' => 'MAX_ERRORS',
                default => strtoupper($name),
            };
            $names[] = defined("{$this->class}::{$constant}") ? $constant : '$'.$name;
        }

        return $names;
    }

    public function shortName(): string
    {
        return class_basename($this->class);
    }

    /**
     * The payload the target app's worker receives, with example values.
     */
    public function examplePayload(): string
    {
        return json_encode([
            'version' => 1,
            'id' => '01a25108-7c3e-7b52-9f1d-2e6a0c4b8d71',
            'job' => $this->name,
            'data' => self::example($this->fields),
            'dispatched_at' => 1796645100,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  list<array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}>  $fields
     * @return array<string, mixed>|object
     */
    private static function example(array $fields): array|object
    {
        $data = [];

        foreach ($fields as $field) {
            $type = $field['type'];

            $data[$field['key']] = match (true) {
                $field['optional'] && (is_scalar($field['default']) || is_array($field['default'])) => $field['default'],
                $type === 'int' => 42,
                $type === 'float' => 0.5,
                $type === 'string' => 'example',
                $type === 'bool' => true,
                $type === 'array' => [],
                $type === null => null,
                is_subclass_of($type, BackedEnum::class) => $type::cases()[0]->value,
                is_a($type, DateTimeInterface::class, true) => Field::formatDateTime(new \DateTimeImmutable('2026-12-04 10:30:00')),
                is_a($type, PortableData::class, true) => self::example(PayloadMapper::describe($type)),
                default => null,
            };
        }

        return $data === [] ? (object) [] : $data;
    }

    /**
     * The job's file and the app classes it uses, following references a few
     * levels deep.
     *
     * @return array{0: array<class-string, string>, 1: bool}
     */
    private static function sources(string $class, string $appPath): array
    {
        $sources = [];
        $queue = [[$class, 0]];
        $size = 0;

        while ($queue !== []) {
            [$next, $depth] = array_shift($queue);

            if (isset($sources[$next])) {
                continue;
            }

            $file = (string) (new ReflectionClass($next))->getFileName();
            $size += (int) filesize($file);

            if ($size > self::MAX_SOURCE && $sources !== []) {
                return [$sources, true];
            }

            $sources[$next] = $file;

            if ($depth >= 3) {
                continue;
            }

            foreach (self::references($file) as $reference) {
                if (isset($sources[$reference]) || ! self::exists($reference)) {
                    continue;
                }

                $referenced = (string) (new ReflectionClass($reference))->getFileName();

                if ($referenced !== '' && str_starts_with($referenced, $appPath.DIRECTORY_SEPARATOR)) {
                    $queue[] = [$reference, $depth + 1];
                }
            }
        }

        return [$sources, false];
    }

    private static function exists(string $class): bool
    {
        try {
            return class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Every class name a PHP file mentions, resolved against its namespace and
     * imports.
     *
     * @return list<string>
     */
    private static function references(string $file): array
    {
        $tokens = PhpToken::tokenize((string) file_get_contents($file));
        $namespace = '';
        $imports = [];
        $names = [];
        $depth = 0;

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            } elseif ($token->is(T_NAMESPACE)) {
                $namespace = '';

                while (++$i < $count && ! in_array($tokens[$i]->text, [';', '{'], true)) {
                    $namespace .= trim($tokens[$i]->text);
                }

                $depth += $tokens[$i]->text === '{' ? 1 : 0;
            } elseif ($token->is(T_USE) && $depth === 0) {
                $statement = '';

                while (++$i < $count && $tokens[$i]->text !== ';') {
                    $statement .= $tokens[$i]->text;
                }

                if (preg_match('/^\s*(function|const)\s/', $statement) || str_contains($statement, '{')) {
                    continue;
                }

                foreach (explode(',', $statement) as $import) {
                    $parts = preg_split('/\s+as\s+/i', trim($import));
                    $imported = ltrim($parts[0], '\\');
                    $imports[strtolower($parts[1] ?? class_basename($imported))] = $imported;
                }
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[] = $token->text;
            }
        }

        $resolved = [];

        foreach (array_unique($names) as $name) {
            if (str_starts_with($name, '\\')) {
                $resolved[] = ltrim($name, '\\');

                continue;
            }

            $first = strtolower(strtok($name, '\\'));
            $rest = substr($name, strlen($first));

            $resolved[] = isset($imports[$first])
                ? $imports[$first].$rest
                : ltrim($namespace.'\\'.$name, '\\');
        }

        return array_values(array_unique($resolved));
    }

    /**
     * The database connections and tables the code uses, as far as the source
     * shows them: connection('…'), table('…'), join('…'), and Eloquent models.
     *
     * @param  list<class-string>  $classes
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array{connection: string, columns: list<array{name: string, type: string, nullable: bool}>}>}
     */
    private static function database(string $code, array $classes): array
    {
        preg_match_all('/connection\(\s*[\'"]([A-Za-z0-9_\-]+)[\'"]/', $code, $connectionMatches);
        preg_match_all('/(?:table|join|leftJoin|rightJoin|from|into)\(\s*[\'"]([A-Za-z0-9_]+)[\'"]/', $code, $tableMatches);

        $names = array_values(array_unique($connectionMatches[1]));
        $wanted = array_fill_keys($tableMatches[1], null);

        foreach ($classes as $class) {
            if (is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
                try {
                    $model = new $class;
                    $wanted[$model->getTable()] = $model->getConnectionName();
                    $names[] = $model->getConnectionName() ?? config('database.default');
                } catch (Throwable) {
                    // A model that can't be built without arguments: skip it.
                }
            }
        }

        if ($names === [] && $wanted !== []) {
            $names[] = config('database.default');
        }

        $connections = [];

        foreach (array_unique(array_filter($names)) as $name) {
            $config = config("database.connections.{$name}");

            if (is_array($config)) {
                $connections[$name] = array_filter(
                    array_intersect_key($config, array_flip(['driver', 'host', 'port', 'database', 'username', 'schema', 'search_path'])),
                    fn ($value) => $value !== null && $value !== '',
                );
            }
        }

        $tables = [];

        foreach (array_keys($wanted) as $table) {
            foreach ($wanted[$table] !== null ? [$wanted[$table]] : array_keys($connections) as $connection) {
                try {
                    if (! Schema::connection($connection)->hasTable($table)) {
                        continue;
                    }

                    $tables[$table] = [
                        'connection' => $connection,
                        'columns' => array_map(fn (array $column) => [
                            'name' => $column['name'],
                            'type' => $column['type'] ?? $column['type_name'],
                            'nullable' => (bool) $column['nullable'],
                        ], Schema::connection($connection)->getColumns($table)),
                    ];

                    break;
                } catch (Throwable) {
                    // The database isn't reachable from here: the prompt lists the table without columns.
                }
            }

            $tables[$table] ??= ['connection' => $wanted[$table] ?? (array_key_first($connections) ?? ''), 'columns' => []];
        }

        return [$connections, $tables];
    }
}
