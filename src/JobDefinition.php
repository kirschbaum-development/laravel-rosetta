<?php

namespace Rosetta;

use Illuminate\Queue\Attributes\Queue;
use ReflectionClass;
use Rosetta\Contracts\PortableJob;
use UnitEnum;

use function Illuminate\Support\enum_value;

/**
 * Everything this application knows about one portable job: its typed class,
 * who consumes it, where it is routed by default, and the retry policy the
 * consumer applies.
 */
final class JobDefinition
{
    /**
     * @param  class-string<PortableJob>|null  $class
     * @param  class-string|null  $handler
     * @param  list<int>  $backoff  seconds before each retry
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $class = null,
        public readonly ?string $consumer = null,
        public readonly ?string $queue = null,
        public readonly ?string $connection = null,
        public readonly bool $handledHere = false,
        public readonly ?string $handler = null,
        public readonly ?int $tries = null,
        public readonly array $backoff = [],
        public readonly ?int $timeout = null,
        public readonly ?int $retryFor = null,
        public readonly ?int $maxErrors = null,
    ) {}

    /**
     * @param  array<string, mixed>  $definition
     */
    public static function fromArray(string $name, array $definition): self
    {
        return new self(
            name: $name,
            class: $definition['class'] ?? null,
            consumer: $definition['consumer'] ?? null,
            queue: $definition['queue'] ?? null,
            connection: $definition['connection'] ?? null,
            handledHere: (bool) ($definition['handled_here'] ?? isset($definition['handler'])),
            handler: $definition['handler'] ?? null,
            tries: $definition['tries'] ?? null,
            backoff: array_values($definition['backoff'] ?? []),
            timeout: $definition['timeout'] ?? null,
            retryFor: $definition['retry_for'] ?? null,
            maxErrors: $definition['max_errors'] ?? null,
        );
    }

    /**
     * Generated constants take precedence over Laravel defaults.
     * Resolve only class metadata: neither registration nor porting has a job instance.
     *
     * @param  class-string<PortableJob>  $class
     * @param  class-string|null  $handler
     */
    public static function fromClass(string $class, ?string $handler = null): self
    {
        $constant = fn (string $name, mixed $default = null) => defined("{$class}::{$name}") ? constant("{$class}::{$name}") : $default;
        $reflection = new ReflectionClass($class);
        $defaults = [];

        foreach (['tries', 'timeout', 'backoff', 'maxExceptions'] as $name) {
            if (! $reflection->hasProperty($name)) {
                continue;
            }

            $property = $reflection->getProperty($name);
            if ($property->isPublic() && ! $property->isStatic()) {
                $defaults[$name] = $property->getDefaultValue();
            }
        }

        $integer = fn (string $name) => is_int($defaults[$name] ?? null) ? $defaults[$name] : null;
        $backoff = $defaults['backoff'] ?? [];

        if (is_int($backoff)) {
            $backoff = [$backoff];
        } elseif (! is_array($backoff) || ! array_is_list($backoff) || array_filter($backoff, 'is_int') !== $backoff) {
            $backoff = [];
        }

        return new self(
            name: $class::jobName(),
            class: $class,
            consumer: $constant('CONSUMER'),
            queue: self::defaultQueue($reflection),
            connection: $constant('CONNECTION'),
            handledHere: $handler !== null,
            handler: $handler,
            tries: $constant('TRIES', $integer('tries')),
            backoff: array_values((array) $constant('BACKOFF', $backoff)),
            timeout: $constant('TIMEOUT', $integer('timeout')),
            retryFor: $constant('RETRY_FOR'),
            maxErrors: $constant('MAX_ERRORS', $integer('maxExceptions')),
        );
    }

    private static function defaultQueue(ReflectionClass $class): ?string
    {
        if (defined("{$class->name}::QUEUE")) {
            return constant("{$class->name}::QUEUE");
        }

        $property = $class->hasProperty('queue') ? $class->getProperty('queue') : null;

        // Constructor parameters are payload fields, even when named "queue".
        if ($property && in_array('queue', array_column($class->getConstructor()?->getParameters() ?? [], 'name'), true)) {
            $property = null;
        }

        // Like Laravel, check the class and its traits before its property,
        // then repeat for parents. No job instance is needed for CLI discovery.
        $supportsAttributes = class_exists(Queue::class);

        do {
            if ($supportsAttributes) {
                foreach ([$class, ...$class->getTraits()] as $source) {
                    $attribute = $source->getAttributes(Queue::class)[0] ?? null;
                    if ($attribute !== null) {
                        return $attribute->newInstance()->queue ?: null;
                    }
                }
            }

            if ($property?->isPublic() && ! $property->isStatic() && $property->getDeclaringClass()->name === $class->name) {
                $value = $property->getDefaultValue();
                if (is_string($value) || $value instanceof UnitEnum) {
                    return (string) enum_value($value) ?: null;
                }
            }
        } while ($class = $class->getParentClass());

        return null;
    }

    public function withHandler(string $handler): self
    {
        return new self(
            $this->name, $this->class, $this->consumer, $this->queue, $this->connection,
            true, $handler, $this->tries, $this->backoff, $this->timeout, $this->retryFor, $this->maxErrors,
        );
    }
}
