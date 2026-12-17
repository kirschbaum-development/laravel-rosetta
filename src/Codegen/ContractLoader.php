<?php

namespace Rosetta\Codegen;

use Rosetta\Codegen\Exceptions\ContractException;
use Rosetta\Codegen\Schema\ContractSet;
use Rosetta\Codegen\Schema\EnumSpec;
use Rosetta\Codegen\Schema\FieldSpec;
use Rosetta\Codegen\Schema\JobSpec;
use Rosetta\Codegen\Schema\ObjectSpec;
use Rosetta\Codegen\Schema\TypeRef;

/**
 * Loads and validates the contracts directory:
 *
 *   contracts/jobs/*.json    one portable job each
 *   contracts/types/*.json   shared named types (objects and enums)
 *
 * A job contract:
 *
 *   {
 *     "job": "podcasts.process",          // stable name, never a class name
 *     "class": "ProcessPodcast",          // type name in every language
 *     "consumer": "go",                   // the app (from rosetta.json) that handles it
 *     "queue": "go",                      // default queue (route to the consumer!)
 *     "options": {"tries": 3, "backoff": [5, 30], "timeout": 120},
 *     "data": { JSON Schema object }
 *   }
 *
 * Supported JSON Schema: object (properties + required), string, string
 * enums, string with format date-time, integer (int64), number (float64),
 * boolean, array (items), and "$ref": "#/types/Name".
 */
final class ContractLoader
{
    private const JOB_NAME = '/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/';

    private const TYPE_NAME = '/^[A-Z][A-Za-z0-9]*$/';

    private const FIELD_NAME = '/^[a-z][a-z0-9_]*$/';

    /** @var array<string, array{node: array<string, mixed>, file: string}> */
    private array $rawTypes = [];

    /** @var array<string, ObjectSpec> */
    private array $objects = [];

    /** @var array<string, EnumSpec> */
    private array $enums = [];

    /** @var array<string, string> type name => where it was defined */
    private array $definedAt = [];

    /** @var array<string, true> */
    private array $resolving = [];

    public function __construct(private readonly RosettaConfig $config) {}

    public function load(): ContractSet
    {
        $directory = $this->config->contracts;

        if (! is_dir($directory)) {
            throw new ContractException("The contracts directory [{$directory}] doesn't exist.");
        }

        foreach ($this->files($directory.'/types') as $file) {
            $node = $this->read($file);
            $name = $node['name'] ?? $node['title'] ?? pathinfo($file, PATHINFO_FILENAME);
            $this->assertTypeName($name, $file);

            if (isset($this->rawTypes[$name])) {
                throw new ContractException("The type \"{$name}\" is defined twice ({$this->rawTypes[$name]['file']} and {$file}).");
            }

            $this->rawTypes[$name] = ['node' => $node, 'file' => $file];
        }

        foreach (array_keys($this->rawTypes) as $name) {
            $this->sharedType($name, 'contracts/types');
        }

        $jobs = [];

        foreach ($this->files($directory.'/jobs') as $file) {
            $job = $this->job($this->read($file), $file);

            if (isset($jobs[$job->job])) {
                throw new ContractException("The job \"{$job->job}\" is defined twice ({$jobs[$job->job]->source} and {$file}).");
            }

            $jobs[$job->job] = $job;
        }

        ksort($jobs);
        ksort($this->objects);
        ksort($this->enums);

        return new ContractSet($jobs, $this->objects, $this->enums);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function job(array $node, string $file): JobSpec
    {
        $where = $this->config->relative($file);
        $name = $node['job'] ?? null;

        if (! is_string($name) || ! preg_match(self::JOB_NAME, $name)) {
            throw new ContractException("[{$where}] needs a \"job\" name like \"podcasts.process\" (lowercase words separated by dots, dashes, or underscores).");
        }

        $class = $node['class'] ?? null;
        $this->assertTypeName($class, $file, 'class');

        $consumer = $node['consumer'] ?? null;
        $app = $this->config->apps[$consumer] ?? null;

        if ($app === null || ! in_array($app->language, ['php', 'go', 'rust'], true)) {
            $apps = implode(', ', array_keys(array_filter($this->config->apps, fn (AppTarget $app) => $app->language !== 'typescript')));

            throw new ContractException("[{$where}] needs a \"consumer\": the app that handles the job ({$apps}).");
        }

        if (! is_array($node['data'] ?? null) || ($node['data']['type'] ?? 'object') !== 'object') {
            throw new ContractException("[{$where}] needs a \"data\" JSON Schema of type object.");
        }

        $this->claimTypeName($class, $where);
        $data = $this->object($class, $node['data'], $where.' data', $where);

        $options = $node['options'] ?? [];
        $backoff = $options['backoff'] ?? [];

        if ($app->language === 'rust') {
            // The job macro rejects zero counts. Zero durations expire immediately.
            foreach (['tries', 'max_errors', 'timeout', 'retry_for'] as $option) {
                if (($options[$option] ?? null) === 0) {
                    throw new ContractException("[{$where}] omit \"{$option}\" or set it to a positive integer for Laravel Rust.");
                }
            }
        }

        return new JobSpec(
            job: $name,
            data: $data,
            consumer: $consumer,
            // Each app's worker reads the queue named after the app.
            queue: $this->optionalString($node, 'queue', $where) ?? $consumer,
            connection: $this->optionalString($node, 'connection', $where),
            tries: $this->optionalInt($options, 'tries', $where),
            backoff: array_map(fn ($seconds) => $this->seconds($seconds, $where), is_array($backoff) ? array_values($backoff) : [$backoff]),
            timeout: $this->optionalInt($options, 'timeout', $where),
            retryFor: $this->optionalInt($options, 'retry_for', $where),
            maxErrors: $this->optionalInt($options, 'max_errors', $where),
            description: $node['description'] ?? $node['data']['description'] ?? null,
            source: $where,
        );
    }

    /**
     * Resolve a shared type from contracts/types by name.
     */
    private function sharedType(string $name, string $where): TypeRef
    {
        if (isset($this->objects[$name])) {
            return TypeRef::object($name);
        }

        if (isset($this->enums[$name])) {
            return TypeRef::enum($name);
        }

        if (! isset($this->rawTypes[$name])) {
            throw new ContractException("[{$where}] refers to the type \"{$name}\", which isn't defined in contracts/types.");
        }

        if (isset($this->resolving[$name])) {
            throw new ContractException("The type \"{$name}\" refers to itself; recursive types aren't supported.");
        }

        $this->resolving[$name] = true;
        ['node' => $node, 'file' => $file] = $this->rawTypes[$name];
        $file = $this->config->relative($file);

        try {
            if (($node['type'] ?? null) === 'string' && isset($node['enum'])) {
                $this->claimTypeName($name, $file);

                return $this->enumType($name, $node, $file);
            }

            if (($node['type'] ?? null) === 'object') {
                $this->claimTypeName($name, $file);
                $this->object($name, $node, $file, $file);

                return TypeRef::object($name);
            }

            throw new ContractException("[{$file}] must define an object (\"type\": \"object\") or a string enum (\"type\": \"string\", \"enum\": [...]).");
        } finally {
            unset($this->resolving[$name]);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function object(string $name, array $node, string $path, string $where): ObjectSpec
    {
        foreach (['oneOf', 'anyOf', 'allOf', 'patternProperties'] as $unsupported) {
            if (isset($node[$unsupported])) {
                throw new ContractException("[{$path}] uses \"{$unsupported}\", which portable contracts don't support yet.");
            }
        }

        $properties = $node['properties'] ?? [];

        if (! is_array($properties)) {
            throw new ContractException("[{$path}] has invalid \"properties\".");
        }

        $required = $node['required'] ?? [];

        foreach ($required as $field) {
            if (! array_key_exists($field, $properties)) {
                throw new ContractException("[{$path}] requires \"{$field}\", which isn't one of its properties.");
            }
        }

        $fields = [];

        foreach ($properties as $field => $schema) {
            if (! preg_match(self::FIELD_NAME, (string) $field)) {
                throw new ContractException("[{$path}] has the field \"{$field}\"; field names must be snake_case.");
            }

            if (! is_array($schema)) {
                throw new ContractException("[{$path}.{$field}] must be a JSON Schema object.");
            }

            $fields[] = new FieldSpec(
                name: $field,
                type: $this->type($schema, $name.Naming::pascal($field), "{$path}.{$field}", $where),
                required: in_array($field, $required, true),
                description: $schema['description'] ?? null,
            );
        }

        return $this->objects[$name] = new ObjectSpec($name, $fields, $node['description'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function type(array $node, string $inlineName, string $path, string $where): TypeRef
    {
        if (isset($node['$ref'])) {
            if (! is_string($node['$ref']) || ! preg_match('~^#/types/([A-Za-z0-9]+)$~', $node['$ref'], $matches)) {
                throw new ContractException("[{$path}] refers to {$node['$ref']}; references must look like \"#/types/Name\".");
            }

            return $this->sharedType($matches[1], $path);
        }

        $type = $node['type'] ?? null;

        if (is_array($type)) {
            throw new ContractException("[{$path}] has several types; make the field optional (leave it out of \"required\") instead of adding \"null\".");
        }

        return match ($type) {
            'string' => match (true) {
                isset($node['enum']) => $this->inlineEnum($node, $inlineName, $path, $where),
                ($node['format'] ?? null) === 'date-time' => TypeRef::scalar(TypeRef::DATETIME),
                default => TypeRef::scalar(TypeRef::STRING),
            },
            'integer' => TypeRef::scalar(TypeRef::INT),
            'number' => TypeRef::scalar(TypeRef::FLOAT),
            'boolean' => TypeRef::scalar(TypeRef::BOOL),
            'array' => is_array($node['items'] ?? null)
                ? TypeRef::list($this->type($node['items'], $inlineName.'Item', $path.'[]', $where))
                : throw new ContractException("[{$path}] is an array without \"items\"."),
            'object' => $this->inlineObject($node, $inlineName, $path, $where),
            default => throw new ContractException("[{$path}] has the unsupported type ".json_encode($type).'.'),
        };
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function inlineEnum(array $node, string $inlineName, string $path, string $where): TypeRef
    {
        $name = $node['title'] ?? $inlineName;
        $this->assertTypeName($name, $path);
        $this->claimTypeName($name, $where);

        return $this->enumType($name, $node, $path);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function inlineObject(array $node, string $inlineName, string $path, string $where): TypeRef
    {
        if (! isset($node['properties'])) {
            throw new ContractException("[{$path}] is an object without \"properties\"; maps aren't supported yet.");
        }

        $name = $node['title'] ?? $inlineName;
        $this->assertTypeName($name, $path);
        $this->claimTypeName($name, $where);
        $this->object($name, $node, $path, $where);

        return TypeRef::object($name);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function enumType(string $name, array $node, string $path): TypeRef
    {
        $values = $node['enum'];

        if (! is_array($values) || $values === [] || array_filter($values, fn ($value) => ! is_string($value) || $value === '') !== []) {
            throw new ContractException("[{$path}] must list its enum values as non-empty strings.");
        }

        $variants = array_map(Naming::variant(...), $values);

        if (count(array_unique($variants)) !== count($variants)) {
            throw new ContractException("[{$path}] has enum values that collide once turned into identifiers.");
        }

        $this->enums[$name] = new EnumSpec($name, array_values($values), $node['description'] ?? null);

        return TypeRef::enum($name);
    }

    private function claimTypeName(string $name, string $where): void
    {
        if (isset($this->definedAt[$name])) {
            throw new ContractException("The type name \"{$name}\" is used twice ({$this->definedAt[$name]} and {$where}). Give one of them a \"title\".");
        }

        $this->definedAt[$name] = $where;
    }

    private function assertTypeName(mixed $name, string $where, string $key = 'name'): void
    {
        if (! is_string($name) || ! preg_match(self::TYPE_NAME, $name)) {
            throw new ContractException(sprintf('[%s] needs a "%s" in PascalCase, %s given.', $this->config->relative($where), $key, json_encode($name)));
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function optionalString(array $node, string $key, string $where): ?string
    {
        $value = $node[$key] ?? null;

        if ($value !== null && (! is_string($value) || $value === '')) {
            throw new ContractException("[{$where}] \"{$key}\" must be a non-empty string.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function optionalInt(array $node, string $key, string $where): ?int
    {
        $value = $node[$key] ?? null;

        if ($value !== null && (! is_int($value) || $value < 0)) {
            throw new ContractException("[{$where}] option \"{$key}\" must be a non-negative integer.");
        }

        return $value;
    }

    private function seconds(mixed $value, string $where): int
    {
        if (! is_int($value) || $value < 0) {
            throw new ContractException("[{$where}] backoff must be seconds as non-negative integers.");
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = glob($directory.'/*.json') ?: [];
        sort($files);

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $file): array
    {
        $node = json_decode((string) file_get_contents($file), true);

        if (! is_array($node)) {
            throw new ContractException('['.$this->config->relative($file).'] isn\'t valid JSON: '.json_last_error_msg());
        }

        return $node;
    }
}
