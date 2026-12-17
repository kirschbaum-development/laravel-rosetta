<?php

namespace Rosetta\Queue;

use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ClearableQueue;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue;
use InvalidArgumentException;
use Rosetta\Contracts\PortableJob;
use Rosetta\Outgoing;
use Rosetta\Payload;
use Rosetta\Registry;

/**
 * Base class for queue connections that speak the portable (v1) protocol
 * shared with Laravel Go and Laravel Rust.
 *
 * Only portable jobs can be pushed here: PHP-serialized jobs (classes using
 * SerializesModels, closures, mailables...) belong on a regular connection.
 */
abstract class RosettaQueue extends Queue implements ClearableQueue, QueueContract
{
    public function __construct(
        protected Registry $registry,
        protected string $default = 'default',
        protected int $retryAfter = 90,
        $dispatchAfterCommit = false,
    ) {
        if ($retryAfter < 1) {
            throw new InvalidArgumentException('Rosetta retry_after must be a positive number of seconds. Check ROSETTA_RETRY_AFTER or the queue connection.');
        }

        $this->dispatchAfterCommit = $dispatchAfterCommit;
    }

    /**
     * Store an encoded payload on a queue, available after $delay seconds.
     */
    abstract protected function store(string $queue, string $payload, int $delay): void;

    /**
     * Push a job onto the queue.
     *
     * Accepts a PortableJob, an Outgoing job, or a job name with its data:
     *
     *   Queue::connection('rosetta')->push('podcasts.process', ['podcast_id' => 1]);
     *
     * @param  PortableJob|Outgoing|string  $job
     * @param  array<string, mixed>|string  $data
     * @param  string|null  $queue
     */
    public function push($job, $data = '', $queue = null)
    {
        return $this->pushOutgoing($this->outgoing($job, $data), $queue);
    }

    /**
     * @param  DateTimeInterface|DateInterval|int  $delay
     * @param  PortableJob|Outgoing|string  $job
     * @param  array<string, mixed>|string  $data
     * @param  string|null  $queue
     */
    public function later($delay, $job, $data = '', $queue = null)
    {
        return $this->pushOutgoing($this->outgoing($job, $data), $queue, $delay);
    }

    /**
     * @param  iterable<PortableJob|Outgoing>  $jobs
     * @param  array<string, mixed>|string  $data
     * @param  string|null  $queue
     */
    public function bulk($jobs, $data = '', $queue = null)
    {
        foreach ($jobs as $job) {
            $this->push($job, $data, $queue);
        }
    }

    /**
     * Push an outgoing job, honoring after-commit dispatching and raising
     * Laravel's JobQueueing / JobQueued events.
     */
    public function pushOutgoing(Outgoing $outgoing, ?string $queue = null, DateTimeInterface|DateInterval|int|null $delay = null): string
    {
        $queue = $this->getQueue($queue ?? $outgoing->definition->queue);
        $seconds = $delay === null ? 0 : max(0, $this->secondsUntil($delay));

        return $this->enqueueUsing(
            $outgoing,
            $outgoing->payload->encode(),
            $queue,
            $delay,
            function (string $payload, string $queue) use ($outgoing, $seconds) {
                $this->store($queue, $payload, $seconds);

                return $outgoing->payload->id;
            },
        ) ?? $outgoing->payload->id;
    }

    /**
     * Push a raw v1 payload onto the queue. Payloads coming back through
     * Laravel's tooling (queue:retry) are normalized to canonical v1 JSON.
     *
     * @param  string  $payload
     * @param  string|null  $queue
     * @param  array{delay?: int}  $options
     */
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        // A payload carrying Laravel's `uuid` key went through a failed job
        // provider: this is `queue:retry`. Like Laravel Go and Rust, a retry
        // restarts the job's retry_for window.
        $retrying = str_contains($payload, '"uuid"') && array_key_exists('uuid', json_decode($payload, true) ?? []);

        $normalized = Payload::decode(Payload::normalize($payload));

        if ($retrying) {
            $normalized = $normalized->withDispatchedAt(now()->getTimestamp());
        }

        $this->store($this->getQueue($queue), $normalized->encode(), (int) ($options['delay'] ?? 0));

        return $normalized->id;
    }

    /**
     * Total jobs on the queue: pending, delayed, and reserved.
     *
     * @param  string|null  $queue
     */
    public function size($queue = null)
    {
        return $this->pendingSize($queue) + $this->delayedSize($queue) + $this->reservedSize($queue);
    }

    public function getQueue(?string $queue): string
    {
        return $queue ?: $this->default;
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    public function getRegistry(): Registry
    {
        return $this->registry;
    }

    /**
     * @param  PortableJob|Outgoing|string  $job
     * @param  array<string, mixed>|string  $data
     */
    protected function outgoing($job, $data): Outgoing
    {
        if ($job instanceof Outgoing) {
            return $job;
        }

        if ($job instanceof PortableJob || is_string($job)) {
            return Outgoing::for($this->registry, $job, is_array($data) ? $data : []);
        }

        throw new InvalidArgumentException(sprintf(
            'Only portable jobs can be pushed to the "%s" connection; [%s] isn\'t one. Generate a portable job from a contract, or use a regular queue connection for PHP-only jobs.',
            $this->getConnectionName(), get_debug_type($job),
        ));
    }

    /**
     * The current time in Unix milliseconds, on Laravel's (fakeable) clock.
     */
    protected function nowMs(int $plusSeconds = 0): int
    {
        // Match the native workers: round deadlines up and eligibility checks down.
        $now = now();
        $micros = $now->micro + ($plusSeconds > 0 ? 999 : 0);

        return ($now->getTimestamp() + $plusSeconds) * 1000 + intdiv($micros, 1000);
    }
}
