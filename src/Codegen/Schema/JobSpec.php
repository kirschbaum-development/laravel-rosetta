<?php

namespace Rosetta\Codegen\Schema;

/**
 * A portable job contract: its stable name, the application that consumes
 * it, its default routing, the consumer's retry policy, and its data.
 */
final class JobSpec
{
    /**
     * @param  list<int>  $backoff  seconds before each retry
     */
    public function __construct(
        public readonly string $job,
        public readonly ObjectSpec $data,
        public readonly string $consumer,
        public readonly ?string $queue = null,
        public readonly ?string $connection = null,
        public readonly ?int $tries = null,
        public readonly array $backoff = [],
        public readonly ?int $timeout = null,
        public readonly ?int $retryFor = null,
        public readonly ?int $maxErrors = null,
        public readonly ?string $description = null,
        public readonly string $source = '',
    ) {}

    public function className(): string
    {
        return $this->data->name;
    }

    public function consumedBy(string $app): bool
    {
        return $this->consumer === $app;
    }
}
