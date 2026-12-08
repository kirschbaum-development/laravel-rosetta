<?php

namespace Rosetta\Codegen\Generators;

use Rosetta\Codegen\AppTarget;
use Rosetta\Codegen\GeneratedFile;
use Rosetta\Codegen\Naming;
use Rosetta\Codegen\RosettaConfig;
use Rosetta\Codegen\Schema\ContractSet;
use Rosetta\Codegen\Schema\EnumSpec;
use Rosetta\Codegen\Schema\FieldSpec;
use Rosetta\Codegen\Schema\JobSpec;
use Rosetta\Codegen\Schema\ObjectSpec;
use Rosetta\Codegen\Schema\TypeRef;

/**
 * Generates readonly PHP classes that carry their name, queue, and (for jobs
 * this app consumes) retry policy as constants, backed enums, a manifest of
 * the jobs this app consumes, and (once) handler stubs for them.
 *
 *   {path}/Jobs/{Class}.php        typed, dispatchable jobs
 *   {path}/Types/{Name}.php        shared objects and enums
 *   {path}/Manifest.php            the jobs this app consumes and their handlers (only if any)
 *   {path}/Handlers/{Class}Handler.php   created once, yours to edit
 */
final class PhpGenerator implements Generator
{
    private string $namespace;

    private ContractSet $contracts;

    private AppTarget $app;

    public function generate(ContractSet $contracts, AppTarget $app, RosettaConfig $config): array
    {
        $this->namespace = trim((string) $app->option('namespace', 'App\\Rosetta'), '\\');
        $this->contracts = $contracts;
        $this->app = $app;

        $files = [];

        foreach ($contracts->jobs as $job) {
            $files[] = new GeneratedFile("{$app->path}/Jobs/{$job->className()}.php", $this->job($job));

            if ($job->consumedBy($app->name)) {
                $files[] = GeneratedFile::scaffold("{$app->path}/Handlers/{$job->className()}Handler.php", $this->handler($job));
            }
        }

        foreach ($contracts->objects as $object) {
            if (! $this->isJobData($object)) {
                $files[] = new GeneratedFile("{$app->path}/Types/{$object->name}.php", $this->object($object));
            }
        }

        foreach ($contracts->enums as $enum) {
            $files[] = new GeneratedFile("{$app->path}/Types/{$enum->name}.php", $this->enum($enum));
        }

        if ($consumed = $contracts->consumedBy($app->name)) {
            $files[] = new GeneratedFile("{$app->path}/Manifest.php", $this->manifest($consumed));
        }

        return $files;
    }

    public function ownedDirectories(AppTarget $app): array
    {
        // The app path itself holds Manifest.php, removed once nothing is consumed here.
        return [$app->path, "{$app->path}/Jobs", "{$app->path}/Types"];
    }

    private function job(JobSpec $job): string
    {
        $where = $job->queue ? "on the \"{$job->queue}\" queue" : 'on its connection\'s default queue';

        $doc = $this->docLines([
            $job->description,
            $job->description ? '' : null,
            "Portable job \"{$job->job}\", consumed by the \"{$job->consumer}\" app {$where}.",
        ]);

        return $this->classFile(
            "{$this->namespace}\\Jobs",
            $job->data,
            $job->source,
            $doc,
            implements: 'PortableJob',
            uses: ['Rosetta\\Concerns\\Dispatchable', 'Rosetta\\Contracts\\PortableJob'],
            body: "    use Dispatchable;\n\n".$this->jobConstants($job)."\n",
            extraMethods: "\n    public static function jobName(): string\n    {\n        return self::NAME;\n    }\n",
        );
    }

    private function object(ObjectSpec $object): string
    {
        return $this->classFile(
            "{$this->namespace}\\Types",
            $object,
            'contracts',
            $this->docLines([$object->description]),
            implements: 'PortableData',
            uses: ['Rosetta\\Contracts\\PortableData'],
        );
    }

    /**
     * @param  list<string>  $uses
     */
    private function classFile(
        string $namespace,
        ObjectSpec $object,
        string $source,
        string $doc,
        string $implements,
        array $uses,
        string $body = '',
        string $extraMethods = '',
    ): string {
        $fields = $this->ordered($object->fields);

        foreach ($fields as $field) {
            foreach ($this->namedTypes($field->type) as $type) {
                if ($namespace !== "{$this->namespace}\\Types") {
                    $uses[] = "{$this->namespace}\\Types\\{$type}";
                }
            }

            if ($field->type->uses(TypeRef::DATETIME)) {
                $uses[] = 'DateTimeInterface';
            }
        }

        $uses[] = 'Rosetta\\Support\\Field';
        $uses = array_unique($uses);
        sort($uses);

        $params = [];
        $paramDocs = [];

        foreach ($fields as $field) {
            $type = $this->phpType($field->type, ! $field->required);
            $params[] = "        public readonly {$type} \${$this->property($field)}".($field->required ? '' : ' = null').',';

            if ($field->type->kind === TypeRef::LIST) {
                $paramDocs[] = '     * @param  '.$this->docType($field->type).($field->required ? '' : '|null').'  $'.$this->property($field);
            }
        }

        $constructorDoc = $paramDocs === [] ? '' : "    /**\n".implode("\n", $paramDocs)."\n     */\n";

        $toPayload = [];
        $fromPayload = [];

        foreach ($object->fields as $field) {
            $toPayload[] = "            '{$field->name}' => ".$this->encode($field->type, '$this->'.$this->property($field), ! $field->required).',';
        }

        foreach ($fields as $field) {
            $reader = $field->required ? 'required' : 'optional';
            $fromPayload[] = "            {$this->property($field)}: Field::{$reader}(\$data, '{$field->name}', {$this->caster($field->type)}),";
        }

        $useLines = implode("\n", array_map(fn (string $use) => "use {$use};", $uses));
        $className = $object->name;
        $paramsCode = $params === [] ? '' : "\n".implode("\n", $params)."\n    ";
        $toPayloadCode = implode("\n", $toPayload);
        $fromPayloadCode = $fromPayload === [] ? '' : "\n".implode("\n", $fromPayload)."\n        ";

        return <<<PHP
<?php

// Code generated by Rosetta from {$source}. DO NOT EDIT.

namespace {$namespace};

{$useLines}

{$doc}final class {$className} implements {$implements}
{
{$body}{$constructorDoc}    public function __construct({$paramsCode}) {}
{$extraMethods}
    public function toPayload(): array
    {
        return [
{$toPayloadCode}
        ];
    }

    public static function fromPayload(array \$data): static
    {
        return new self({$fromPayloadCode});
    }
}

PHP;
    }

    private function enum(EnumSpec $enum): string
    {
        $cases = implode("\n", array_map(
            fn (string $value) => '    case '.Naming::variant($value).' = '.$this->string($value).';',
            $enum->values,
        ));

        $doc = $this->docLines([$enum->description]);

        return <<<PHP
<?php

// Code generated by Rosetta from contracts. DO NOT EDIT.

namespace {$this->namespace}\\Types;

{$doc}enum {$enum->name}: string
{
{$cases}
}

PHP;
    }

    /**
     * The jobs this app consumes, and their handlers. Only generated when the
     * app consumes at least one job: an app that only dispatches needs none.
     *
     * @param  list<JobSpec>  $consumed
     */
    private function manifest(array $consumed): string
    {
        $handlers = trim((string) $this->app->option('handlers', "{$this->namespace}\\Handlers"), '\\');
        $uses = [];
        $entries = [];

        foreach ($consumed as $job) {
            $uses[] = "{$this->namespace}\\Jobs\\{$job->className()}";
            $uses[] = "{$handlers}\\{$job->className()}Handler";
            $entries[] = "        {$job->className()}::class => {$job->className()}Handler::class,";
        }

        sort($uses);
        $useLines = implode("\n", array_map(fn (string $use) => "use {$use};", $uses));
        $entriesCode = implode("\n", $entries);

        return <<<PHP
<?php

// Code generated by Rosetta from contracts. DO NOT EDIT.

namespace {$this->namespace};

{$useLines}

/**
 * The portable jobs the "{$this->app->name}" app consumes, and their handlers.
 */
final class Manifest
{
    /** This app's name in rosetta.json: the queue its worker reads. */
    public const APP = {$this->string($this->app->name)};

    public const HANDLERS = [
{$entriesCode}
    ];
}

PHP;
    }

    /**
     * The constants the runtime reads from a job class: its name and queue,
     * and the retry policy when this app consumes the job.
     */
    private function jobConstants(JobSpec $job): string
    {
        $constants = ['NAME' => $this->string($job->job)];

        if ($job->queue !== null) {
            $constants['QUEUE'] = $this->string($job->queue);
        }

        if ($job->connection !== null) {
            $constants['CONNECTION'] = $this->string($job->connection);
        }

        if ($job->consumedBy($this->app->name)) {
            foreach (['TRIES' => $job->tries, 'TIMEOUT' => $job->timeout, 'RETRY_FOR' => $job->retryFor, 'MAX_ERRORS' => $job->maxErrors] as $name => $value) {
                if ($value !== null) {
                    $constants[$name] = (string) $value;
                }
            }

            if ($job->backoff !== []) {
                $constants['BACKOFF'] = '['.implode(', ', $job->backoff).']';
            }
        }

        // One blank line between constants, as Pint formats them.
        return implode("\n", array_map(fn ($name, $value) => "    public const {$name} = {$value};\n", array_keys($constants), $constants));
    }

    private function handler(JobSpec $job): string
    {
        $class = $job->className();

        return <<<PHP
<?php

namespace {$this->namespace}\\Handlers;

use {$this->namespace}\\Jobs\\{$class};

/**
 * Handles the "{$job->job}" portable job ({$job->source}).
 *
 * The contract owns the retry policy; throw to fail an attempt.
 */
class {$class}Handler
{
    public function handle({$class} \$job): void
    {
        //
    }
}

PHP;
    }

    private function phpType(TypeRef $type, bool $nullable): string
    {
        $php = match ($type->kind) {
            TypeRef::STRING => 'string',
            TypeRef::INT => 'int',
            TypeRef::FLOAT => 'float',
            TypeRef::BOOL => 'bool',
            TypeRef::DATETIME => 'DateTimeInterface',
            TypeRef::ENUM, TypeRef::OBJECT => $type->name,
            TypeRef::LIST => 'array',
        };

        return $nullable ? "?{$php}" : $php;
    }

    private function docType(TypeRef $type): string
    {
        return match ($type->kind) {
            TypeRef::LIST => 'list<'.$this->docType($type->items).'>',
            default => $this->phpType($type, false),
        };
    }

    /**
     * The expression that writes a value in its wire shape.
     */
    private function encode(TypeRef $type, string $expression, bool $nullable, int $depth = 0): string
    {
        $arrow = $nullable ? '?->' : '->';

        switch ($type->kind) {
            case TypeRef::DATETIME:
                return "Field::formatDateTime({$expression})";
            case TypeRef::ENUM:
                return "{$expression}{$arrow}value";
            case TypeRef::OBJECT:
                return "{$expression}{$arrow}toPayload()";
            case TypeRef::LIST:
                $item = '$item'.($depth ?: '');
                $inner = $this->encode($type->items, $item, false, $depth + 1);
                $list = $inner === $item ? "array_values({$expression})" : 'array_map(fn ($item'.($depth ?: '').") => {$inner}, array_values({$expression}))";

                return $nullable ? "{$expression} === null ? null : {$list}" : $list;
            default:
                return $expression;
        }
    }

    /**
     * The callable that reads a value from its wire shape.
     */
    private function caster(TypeRef $type): string
    {
        return match ($type->kind) {
            TypeRef::STRING => 'Field::string(...)',
            TypeRef::INT => 'Field::int(...)',
            TypeRef::FLOAT => 'Field::float(...)',
            TypeRef::BOOL => 'Field::bool(...)',
            TypeRef::DATETIME => 'Field::dateTime(...)',
            TypeRef::ENUM => "fn (mixed \$value, string \$path) => Field::enum(\$value, \$path, {$type->name}::class)",
            TypeRef::OBJECT => "fn (mixed \$value, string \$path) => Field::object(\$value, \$path, {$type->name}::class)",
            TypeRef::LIST => "fn (mixed \$value, string \$path) => Field::list(\$value, \$path, {$this->caster($type->items)})",
        };
    }

    /**
     * Required parameters first, so optional ones can default to null.
     *
     * @param  list<FieldSpec>  $fields
     * @return list<FieldSpec>
     */
    private function ordered(array $fields): array
    {
        return [
            ...array_values(array_filter($fields, fn (FieldSpec $field) => $field->required)),
            ...array_values(array_filter($fields, fn (FieldSpec $field) => ! $field->required)),
        ];
    }

    /**
     * @return list<string>
     */
    private function namedTypes(TypeRef $type): array
    {
        return match ($type->kind) {
            TypeRef::ENUM, TypeRef::OBJECT => [$type->name],
            TypeRef::LIST => $this->namedTypes($type->items),
            default => [],
        };
    }

    private function isJobData(ObjectSpec $object): bool
    {
        foreach ($this->contracts->jobs as $job) {
            if ($job->data === $object) {
                return true;
            }
        }

        return false;
    }

    private function property(FieldSpec $field): string
    {
        return Naming::camel($field->name);
    }

    /**
     * @param  list<string|null>  $lines
     */
    private function docLines(array $lines): string
    {
        $lines = array_values(array_filter($lines, fn (?string $line) => $line !== null));

        if ($lines === [] || $lines === ['']) {
            return '';
        }

        $body = [];

        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, 100)) as $wrapped) {
                $body[] = rtrim(' * '.$wrapped);
            }
        }

        return "/**\n".implode("\n", $body)."\n */\n";
    }

    private function string(string $value): string
    {
        return "'".addcslashes($value, "'\\")."'";
    }
}
