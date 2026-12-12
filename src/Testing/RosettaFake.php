<?php

namespace Rosetta\Testing;

use Closure;
use DateInterval;
use DateTimeInterface;
use PHPUnit\Framework\Assert as PHPUnit;
use Rosetta\Contracts\PortableJob;
use Rosetta\Outgoing;
use Rosetta\Rosetta;

/**
 * Records portable dispatches instead of pushing them.
 *
 *   Rosetta::fake();
 *   // ...
 *   Rosetta::assertDispatched(ProcessPodcast::class, fn (ProcessPodcast $job) => $job->podcastId === 42);
 *   Rosetta::assertDispatchedOn('go', ProcessPodcast::class);
 *   Rosetta::assertDispatchedWithPayload(ProcessPodcast::class, ['podcast_id' => 42]);
 *
 * It records what the app asked to send, encoded exactly as it would be sent.
 * It doesn't prove that the job was stored, delivered, or run: for that, see
 * ForeignWorker.
 */
class RosettaFake extends Rosetta
{
    /** @var list<array{outgoing: Outgoing, connection: string, queue: string, delay: mixed, json: string}> */
    protected array $dispatched = [];

    public function __construct(protected Rosetta $rosetta)
    {
        parent::__construct(app('queue'), $rosetta->registry(), $rosetta->defaultConnection);
    }

    public function push(
        PortableJob|string $job,
        array $data = [],
        ?string $connection = null,
        ?string $queue = null,
        DateTimeInterface|DateInterval|int|null $delay = null,
        ?bool $afterCommit = null,
    ): string {
        $outgoing = Outgoing::for($this->registry, $job, $data);
        $connection ??= $outgoing->definition->connection ?? $this->defaultConnection ?? (string) config('queue.default');

        $this->dispatched[] = [
            'outgoing' => $outgoing,
            'connection' => $connection,
            // The queue the job would land on: the dispatch's, the job's
            // (its QUEUE constant), or the connection's default.
            'queue' => $queue ?? $outgoing->definition->queue ?? (string) config("queue.connections.{$connection}.queue", 'default'),
            'delay' => $delay,
            // Encoded now, as push() would: the job object could change later.
            'json' => $outgoing->payload->encode(),
        ];

        return $outgoing->payload->id;
    }

    /**
     * @param  class-string<PortableJob>|string  $job  a class or a job name
     * @param  (Closure(PortableJob|array<string, mixed>, array{connection: string, queue: string, delay: mixed}): bool)|int|null  $callback
     */
    public function assertDispatched(string $job, Closure|int|null $callback = null): void
    {
        if (is_int($callback)) {
            $count = count($this->dispatched($job));

            PHPUnit::assertSame($callback, $count, "The portable job [{$job}] was dispatched {$count} times instead of {$callback} times.");

            return;
        }

        PHPUnit::assertNotEmpty($this->dispatched($job, $callback), "The expected portable job [{$job}] was not dispatched.");
    }

    /**
     * Assert the job was dispatched to the given queue: the queue it would
     * land on, after the dispatch's onQueue(), the job's QUEUE constant, and
     * the connection's default queue.
     *
     * @param  class-string<PortableJob>|string  $job
     * @param  (Closure(PortableJob|array<string, mixed>, array{connection: string, queue: string, delay: mixed}): bool)|null  $callback
     */
    public function assertDispatchedOn(string $queue, string $job, ?Closure $callback = null): void
    {
        $queues = array_map(fn (array $dispatch) => $dispatch['queue'], $this->dispatches($job));

        PHPUnit::assertNotEmpty($queues, "The expected portable job [{$job}] was not dispatched.");

        PHPUnit::assertNotEmpty(
            $this->dispatched($job, fn ($value, array $dispatch) => $dispatch['queue'] === $queue && ($callback === null || $callback($value, $dispatch))),
            "The portable job [{$job}] was not dispatched to the [{$queue}] queue. It was dispatched to: ".implode(', ', array_unique($queues)).'.',
        );
    }

    /**
     * Assert the job was dispatched at least once with exactly this data, as
     * it goes over the wire: snake_case keys and JSON values. Object keys may
     * be in any order; lists keep theirs.
     *
     * @param  class-string<PortableJob>|string  $job
     * @param  array<string, mixed>|object  $data
     */
    public function assertDispatchedWithPayload(string $job, array|object $data): void
    {
        $sent = array_map(fn (array $dispatch) => Json::canonical(json_decode($dispatch['json'])->data), $this->dispatches($job));

        PHPUnit::assertNotEmpty($sent, "The expected portable job [{$job}] was not dispatched.");

        $expected = Json::canonical(Json::toObjects($data));

        if (in_array($expected, $sent, true)) {
            PHPUnit::assertTrue(true);

            return;
        }

        // Show the closest dispatch as a diff.
        PHPUnit::assertSame($expected, end($sent), "The portable job [{$job}] wasn't dispatched with this data.");
    }

    public function assertNotDispatched(string $job, ?Closure $callback = null): void
    {
        PHPUnit::assertEmpty($this->dispatched($job, $callback), "The unexpected portable job [{$job}] was dispatched.");
    }

    public function assertNothingDispatched(): void
    {
        PHPUnit::assertEmpty($this->dispatched, 'Portable jobs were dispatched unexpectedly.');
    }

    /**
     * @return list<PortableJob|array<string, mixed>>
     */
    public function dispatched(string $job, ?Closure $callback = null): array
    {
        $matches = [];

        foreach ($this->dispatches($job) as $dispatch) {
            $outgoing = $dispatch['outgoing'];
            $value = $outgoing->job ?? $outgoing->payload->dataArray();
            $details = ['connection' => $dispatch['connection'], 'queue' => $dispatch['queue'], 'delay' => $dispatch['delay']];

            if ($callback === null || $callback($value, $details)) {
                $matches[] = $value;
            }
        }

        return $matches;
    }

    /**
     * The JSON payloads sent for a job, exactly as they would be stored.
     *
     * @return list<string>
     */
    public function payloads(string $job): array
    {
        return array_map(fn (array $dispatch) => $dispatch['json'], $this->dispatches($job));
    }

    /**
     * @return list<array{outgoing: Outgoing, connection: string, queue: string, delay: mixed, json: string}>
     */
    protected function dispatches(string $job): array
    {
        return array_values(array_filter(
            $this->dispatched,
            fn (array $dispatch) => $dispatch['outgoing']->name() === $job
                || ($dispatch['outgoing']->job !== null && $dispatch['outgoing']->job instanceof $job),
        ));
    }
}
