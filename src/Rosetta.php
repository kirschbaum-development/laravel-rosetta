<?php

namespace Rosetta;

use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use LogicException;
use Rosetta\Contracts\PortableJob;
use Rosetta\Queue\RosettaQueue;

/**
 * The entry point for dispatching portable jobs.
 */
class Rosetta
{
    public function __construct(
        protected QueueFactory $queue,
        protected Registry $registry,
        protected ?string $defaultConnection = null,
    ) {}

    /**
     * Dispatch a typed portable job.
     */
    public function dispatch(PortableJob $job): PendingDispatch
    {
        return new PendingDispatch($this, $job);
    }

    /**
     * Dispatch a job by name with untyped data, for jobs without a
     * generated class.
     *
     * @param  array<string, mixed>  $data
     */
    public function dispatchNamed(string $name, array $data = []): PendingDispatch
    {
        return new PendingDispatch($this, $name, $data);
    }

    /**
     * Push a portable job onto its queue and return its ID.
     *
     * @param  array<string, mixed>  $data
     */
    public function push(
        PortableJob|string $job,
        array $data = [],
        ?string $connection = null,
        ?string $queue = null,
        DateTimeInterface|DateInterval|int|null $delay = null,
        ?bool $afterCommit = null,
    ): string {
        $outgoing = Outgoing::for($this->registry, $job, $data);
        $outgoing->afterCommit = $afterCommit;

        $this->connection($connection ?? $outgoing->definition->connection)
            ->pushOutgoing($outgoing, $queue, $delay);

        return $outgoing->payload->id;
    }

    /**
     * Handle a job name with the given class in this application.
     *
     * @param  class-string  $handler
     */
    public function handle(string $name, string $handler): void
    {
        $this->registry->handle($name, $handler);
    }

    /**
     * Let this app's portable worker (`php artisan queue:work rosetta`) run
     * the job with its own handle() method. Use it to keep a PHP fallback
     * while a job moves to Go or Rust: jobs sent to this app's queue run
     * here, and jobs sent to the foreign app's queue run there.
     *
     * @param  class-string<PortableJob>  $class
     */
    public function handleHere(string $class): void
    {
        $this->registry->handleHere($class);
    }

    public function registry(): Registry
    {
        return $this->registry;
    }

    /**
     * Resolve a portable queue connection.
     */
    public function connection(?string $name = null): RosettaQueue
    {
        $name ??= $this->defaultConnection;
        $connection = $this->queue->connection($name);

        if (! $connection instanceof RosettaQueue) {
            throw new LogicException(sprintf(
                'The queue connection "%s" doesn\'t use a portable driver (rosetta-redis, rosetta-database or rosetta-sqs), so jobs on it can\'t be read by Laravel Go or Laravel Rust.',
                $name ?? 'default',
            ));
        }

        return $connection;
    }
}
