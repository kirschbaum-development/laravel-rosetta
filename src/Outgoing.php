<?php

namespace Rosetta;

use Rosetta\Contracts\PortableJob;

/**
 * A portable job on its way to a queue: the encoded payload plus the
 * dispatch preferences Laravel's queue reads (such as afterCommit).
 *
 * This is the object JobQueueing / JobQueued listeners receive as $event->job.
 */
final class Outgoing
{
    public ?bool $afterCommit = null;

    public function __construct(
        public readonly Payload $payload,
        public readonly JobDefinition $definition,
        public readonly ?PortableJob $job = null,
    ) {}

    /**
     * Build an outgoing job from a typed job, or from a job name and its data.
     *
     * @param  array<string, mixed>  $data
     */
    public static function for(Registry $registry, PortableJob|string $job, array $data = []): self
    {
        if ($job instanceof PortableJob) {
            return new self(Payload::make($job::jobName(), $job->toPayload()), $registry->forJob($job), $job);
        }

        if ($job === '') {
            throw new \InvalidArgumentException('A portable job needs a name.');
        }

        return new self(Payload::make($job, $data), $registry->find($job) ?? new JobDefinition($job));
    }

    public function name(): string
    {
        return $this->payload->job;
    }

    /**
     * Laravel's queue events call displayName() when it exists.
     */
    public function displayName(): string
    {
        return $this->payload->job;
    }
}
