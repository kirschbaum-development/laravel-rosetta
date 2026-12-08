<?php

namespace Rosetta\Queue;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Rosetta\Jobs\DatabaseRosettaJob;
use Rosetta\Registry;

/**
 * A database queue that stores jobs exactly as Laravel Go and Laravel Rust
 * do (go.laravel.com queue/database.go, laravel-rust-queue database.rs):
 *
 *  - jobs(id, queue, payload, attempts, reserved_at, available_at, created_at)
 *    with UTC `timestamp` columns instead of Laravel PHP's integer columns;
 *  - a worker claims a job with an optimistic UPDATE guarded by `attempts`,
 *    and a reservation lapses once reserved_at is older than the lease;
 *  - releasing a job updates its row in place, keeping its attempts.
 */
class DatabaseRosettaQueue extends RosettaQueue
{
    /** How many candidate rows a worker considers per look. */
    protected const CANDIDATES = 5;

    public function __construct(
        Registry $registry,
        protected Connection $database,
        protected string $table = 'jobs',
        string $default = 'default',
        int $retryAfter = 90,
        $dispatchAfterCommit = false,
    ) {
        parent::__construct($registry, $default, $retryAfter, $dispatchAfterCommit);
    }

    protected function store(string $queue, string $payload, int $delay): void
    {
        $now = $this->now();

        $this->table()->insert([
            'queue' => $queue,
            'payload' => $payload,
            'attempts' => 0,
            'available_at' => $this->time($now->copy()->addSeconds($delay)),
            'created_at' => $this->time($now),
        ]);
    }

    /**
     * @param  string|null  $queue
     * @return DatabaseRosettaJob|null
     */
    public function pop($queue = null)
    {
        $queue = $this->getQueue($queue);

        while (true) {
            $now = $this->now();

            $candidates = $this->table()
                ->select(['id', 'attempts'])
                ->where('queue', $queue)
                ->where(fn (Builder $query) => $this->available($query, $now))
                ->orderBy('id')
                ->limit(static::CANDIDATES)
                ->get();

            if ($candidates->isEmpty()) {
                return null;
            }

            foreach ($candidates as $candidate) {
                if ($job = $this->claim((int) $candidate->id, (int) $candidate->attempts, $now, $queue)) {
                    return $job;
                }
            }
        }
    }

    /**
     * Claim a job with an UPDATE that only succeeds if no other worker
     * changed its attempts in the meantime.
     */
    protected function claim(int $id, int $attempts, Carbon $now, string $queue): ?DatabaseRosettaJob
    {
        $claimed = $this->attempt($id, $attempts)
            ->where(fn (Builder $query) => $this->available($query, $now))
            ->update([
                'attempts' => $this->database->raw('attempts + 1'),
                'reserved_at' => $this->time($now),
            ]);

        if ($claimed === 0) {
            return null;
        }

        $row = $this->attempt($id, $attempts + 1)->first(['queue', 'payload']);

        if ($row === null) {
            return null;
        }

        return new DatabaseRosettaJob(
            $this->container, $this, $this->registry, (string) $row->payload,
            $id, $attempts + 1, $this->connectionName, (string) $row->queue,
        );
    }

    public function deleteReserved(int $id, int $attempts): bool
    {
        return $this->attempt($id, $attempts)->delete() > 0;
    }

    public function releaseReserved(int $id, int $attempts, int $delay): bool
    {
        return $this->attempt($id, $attempts)->update([
            'reserved_at' => null,
            'available_at' => $this->time($this->now()->addSeconds(max(0, $delay))),
        ]) > 0;
    }

    public function renewReserved(int $id, int $attempts): bool
    {
        return $this->attempt($id, $attempts)
            ->whereNotNull('reserved_at')
            ->update(['reserved_at' => $this->time($this->now())]) > 0;
    }

    /**
     * @param  string|null  $queue
     */
    public function pendingSize($queue = null)
    {
        $now = $this->now();

        return $this->onQueue($queue)->where(fn (Builder $query) => $this->available($query, $now))->count();
    }

    /**
     * @param  string|null  $queue
     */
    public function delayedSize($queue = null)
    {
        return $this->onQueue($queue)
            ->whereNull('reserved_at')
            ->where('available_at', '>', $this->time($this->now()))
            ->count();
    }

    /**
     * @param  string|null  $queue
     */
    public function reservedSize($queue = null)
    {
        return $this->onQueue($queue)
            ->where('reserved_at', '>', $this->time($this->now()->subSeconds($this->retryAfter)))
            ->count();
    }

    /**
     * @param  string|null  $queue
     */
    public function creationTimeOfOldestPendingJob($queue = null)
    {
        $now = $this->now();

        $createdAt = $this->onQueue($queue)
            ->where(fn (Builder $query) => $this->available($query, $now))
            ->orderBy('id')
            ->value('created_at');

        return $createdAt === null ? null : Carbon::parse($createdAt, 'UTC')->getTimestamp();
    }

    /**
     * @param  string  $queue
     * @return int
     */
    public function clear($queue)
    {
        return $this->onQueue($queue)->delete();
    }

    /**
     * Jobs a worker may take now: due and unreserved, or whose reservation
     * lapsed.
     */
    protected function available(Builder $query, Carbon $now): Builder
    {
        return $query
            ->where(fn (Builder $query) => $query->whereNull('reserved_at')->where('available_at', '<=', $this->time($now)))
            ->orWhere('reserved_at', '<=', $this->time($now->copy()->subSeconds($this->retryAfter)));
    }

    /**
     * The job's row, as long as it is on its $attempts-th attempt.
     */
    protected function attempt(int $id, int $attempts): Builder
    {
        return $this->table()->where('id', $id)->where('attempts', $attempts);
    }

    protected function onQueue(?string $queue): Builder
    {
        return $this->table()->where('queue', $this->getQueue($queue));
    }

    protected function table(): Builder
    {
        return $this->database->table($this->table)->useWritePdo();
    }

    protected function now(): Carbon
    {
        return Carbon::now('UTC');
    }

    /**
     * Go and Rust write UTC timestamps with microsecond precision.
     */
    protected function time(Carbon $time): string
    {
        return $time->copy()->utc()->format('Y-m-d H:i:s.u');
    }

    public function getDatabase(): Connection
    {
        return $this->database;
    }

    public function getTable(): string
    {
        return $this->table;
    }
}
