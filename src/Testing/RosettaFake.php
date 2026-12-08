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
 *   Rosetta::assertDispatched('podcasts.process');
 */
class RosettaFake extends Rosetta
{
    /** @var list<array{outgoing: Outgoing, connection: ?string, queue: ?string, delay: mixed}> */
    protected array $dispatched = [];

    public function __construct(protected Rosetta $rosetta)
    {
        parent::__construct(app('queue'), $rosetta->registry());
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

        $this->dispatched[] = [
            'outgoing' => $outgoing,
            'connection' => $connection ?? $outgoing->definition->connection,
            'queue' => $queue ?? $outgoing->definition->queue,
            'delay' => $delay,
        ];

        return $outgoing->payload->id;
    }

    /**
     * @param  class-string<PortableJob>|string  $job  a class or a job name
     * @param  (Closure(PortableJob|array<string, mixed>, array{connection: ?string, queue: ?string, delay: mixed}): bool)|int|null  $callback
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

        foreach ($this->dispatched as $dispatch) {
            $outgoing = $dispatch['outgoing'];

            if ($outgoing->name() !== $job && ($outgoing->job === null || ! $outgoing->job instanceof $job)) {
                continue;
            }

            $value = $outgoing->job ?? $outgoing->payload->dataArray();

            if ($callback === null || $callback($value, $dispatch)) {
                $matches[] = $value;
            }
        }

        return $matches;
    }
}
