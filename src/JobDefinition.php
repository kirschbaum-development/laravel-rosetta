<?php

namespace Rosetta;

use Rosetta\Contracts\PortableJob;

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
     * Read a definition from a generated job class: its NAME, its QUEUE, and
     * (for jobs this app consumes) its TRIES, BACKOFF, TIMEOUT, RETRY_FOR, and
     * MAX_ERRORS constants.
     *
     * @param  class-string<PortableJob>  $class
     * @param  class-string|null  $handler
     */
    public static function fromClass(string $class, ?string $handler = null): self
    {
        $constant = fn (string $name, mixed $default = null) => defined("{$class}::{$name}") ? constant("{$class}::{$name}") : $default;

        return new self(
            name: $class::jobName(),
            class: $class,
            consumer: $constant('CONSUMER'),
            queue: $constant('QUEUE'),
            connection: $constant('CONNECTION'),
            handledHere: $handler !== null,
            handler: $handler,
            tries: $constant('TRIES'),
            backoff: array_values((array) $constant('BACKOFF', [])),
            timeout: $constant('TIMEOUT'),
            retryFor: $constant('RETRY_FOR'),
            maxErrors: $constant('MAX_ERRORS'),
        );
    }

    public function withHandler(string $handler): self
    {
        return new self(
            $this->name, $this->class, $this->consumer, $this->queue, $this->connection,
            true, $handler, $this->tries, $this->backoff, $this->timeout, $this->retryFor, $this->maxErrors,
        );
    }
}
