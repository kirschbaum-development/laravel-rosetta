<?php

namespace Rosetta;

use DateInterval;
use DateTimeInterface;
use Rosetta\Contracts\PortableJob;

/**
 * A fluent portable dispatch. The job is pushed when this object is
 * destroyed, like Laravel's own PendingDispatch, or explicitly with send().
 *
 *   ProcessPodcast::dispatch(podcastId: 42)->onQueue('media')->delay(60);
 */
class PendingDispatch
{
    protected ?string $connection = null;

    protected ?string $queue = null;

    protected DateTimeInterface|DateInterval|int|null $delay = null;

    protected ?bool $afterCommit = null;

    protected bool $sent = false;

    protected ?string $id = null;

    /**
     * @param  array<string, mixed>  $data  only used when $job is a job name
     */
    public function __construct(
        protected Rosetta $rosetta,
        protected PortableJob|string $job,
        protected array $data = [],
    ) {}

    public function onConnection(?string $connection): static
    {
        $this->connection = $connection;

        return $this;
    }

    public function onQueue(?string $queue): static
    {
        $this->queue = $queue;

        return $this;
    }

    public function delay(DateTimeInterface|DateInterval|int|null $delay): static
    {
        $this->delay = $delay;

        return $this;
    }

    public function afterCommit(): static
    {
        $this->afterCommit = true;

        return $this;
    }

    public function beforeCommit(): static
    {
        $this->afterCommit = false;

        return $this;
    }

    /**
     * Push the job now and return its ID.
     */
    public function send(): string
    {
        if (! $this->sent) {
            $this->sent = true;
            $this->id = $this->rosetta->push($this->job, $this->data, $this->connection, $this->queue, $this->delay, $this->afterCommit);
        }

        return (string) $this->id;
    }

    public function __destruct()
    {
        $this->send();
    }
}
