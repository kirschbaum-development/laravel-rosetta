<?php

namespace Rosetta\Queue;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use LogicException;
use Rosetta\Jobs\RedisRosettaJob;
use Rosetta\Registry;

/**
 * A Redis queue that stores jobs exactly as Laravel Go and Laravel Rust do,
 * so workers written in any of the three languages can share it.
 */
class RedisRosettaQueue extends RosettaQueue
{
    protected bool $prefixChecked = false;

    public function __construct(
        Registry $registry,
        protected RedisFactory $redis,
        protected ?string $connection = null,
        string $default = 'default',
        int $retryAfter = 90,
        protected ?int $blockFor = null,
        $dispatchAfterCommit = false,
    ) {
        parent::__construct($registry, $default, $retryAfter, $dispatchAfterCommit);
    }

    protected function store(string $queue, string $payload, int $delay): void
    {
        $arguments = [$this->memberId(), $payload];

        if ($delay > 0) {
            $arguments[] = (string) $this->nowMs($delay);
        }

        $this->script(LuaScripts::push(), $queue, $arguments);
    }

    /**
     * @param  string|null  $queue
     * @return RedisRosettaJob|null
     */
    public function pop($queue = null)
    {
        $queue = $this->getQueue($queue);

        if ($job = $this->take($queue, false)) {
            return $job;
        }

        if (! $this->blockFor) {
            return null;
        }

        $notified = $this->getConnection()->blpop([LuaScripts::keys($queue)[5]], $this->blockFor);

        return empty($notified) ? null : $this->take($queue, true);
    }

    /**
     * Reserve the next job on the queue, if there is one.
     */
    protected function take(string $queue, bool $notified): ?RedisRosettaJob
    {
        $reserved = $this->script(LuaScripts::reserve(), $queue, [
            (string) $this->nowMs(),
            (string) $this->nowMs($this->retryAfter),
            $notified ? '1' : '0',
        ]);

        if (! is_array($reserved) || count($reserved) < 3) {
            return null;
        }

        [$memberId, $attempts, $payload] = $reserved;

        return new RedisRosettaJob(
            $this->container, $this, $this->registry, (string) $payload,
            (string) $memberId, (int) $attempts, $this->connectionName, $queue,
        );
    }

    /**
     * Delete a reserved job, as long as this worker still owns it.
     */
    public function deleteReserved(string $queue, string $memberId, int $attempts): bool
    {
        return (int) $this->script(LuaScripts::remove(), $queue, [$memberId, (string) $attempts]) === 1;
    }

    /**
     * Release a reserved job back onto the queue after $delay seconds.
     */
    public function releaseReserved(string $queue, string $memberId, int $attempts, int $delay): bool
    {
        $arguments = [$memberId, (string) $attempts];

        if ($delay > 0) {
            $arguments[] = (string) $this->nowMs($delay);
        }

        return (int) $this->script(LuaScripts::release(), $queue, $arguments) === 1;
    }

    /**
     * Extend a running job's reservation by the connection's retry_after.
     */
    public function renewReserved(string $queue, string $memberId, int $attempts): bool
    {
        return (int) $this->script(LuaScripts::renew(), $queue, [$memberId, (string) $attempts, (string) $this->nowMs($this->retryAfter)]) === 1;
    }

    /**
     * @param  string|null  $queue
     */
    public function pendingSize($queue = null)
    {
        return $this->sizes($queue)[0];
    }

    /**
     * @param  string|null  $queue
     */
    public function delayedSize($queue = null)
    {
        return $this->sizes($queue)[1];
    }

    /**
     * @param  string|null  $queue
     */
    public function reservedSize($queue = null)
    {
        return $this->sizes($queue)[2];
    }

    /**
     * @param  string|null  $queue
     */
    public function creationTimeOfOldestPendingJob($queue = null)
    {
        $first = $this->sizes($queue)[3];

        if (! is_string($first)) {
            return null;
        }

        $dispatchedAt = json_decode($first, true)['dispatched_at'] ?? null;

        return is_int($dispatchedAt) && $dispatchedAt > 0 ? $dispatchedAt : null;
    }

    /**
     * @param  string  $queue
     * @return int
     */
    public function clear($queue)
    {
        return (int) $this->script(LuaScripts::clear(), $this->getQueue($queue), []);
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: string|false|null}
     */
    protected function sizes(?string $queue): array
    {
        $sizes = $this->script(LuaScripts::sizes(), $this->getQueue($queue), [(string) $this->nowMs()]);

        return [(int) ($sizes[0] ?? 0), (int) ($sizes[1] ?? 0), (int) ($sizes[2] ?? 0), $sizes[3] ?? null];
    }

    /**
     * @param  list<string>  $arguments
     */
    protected function script(string $script, string $queue, array $arguments): mixed
    {
        $keys = LuaScripts::keys($queue);

        return $this->getConnection()->eval($script, count($keys), ...$keys, ...$arguments);
    }

    /**
     * A random ID for the job's entry in Redis. Like Go and Rust, it is
     * independent from the payload's ID.
     */
    protected function memberId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function getConnection(): Connection
    {
        $connection = $this->redis->connection($this->connection);

        if (! $this->prefixChecked) {
            $this->ensureUnprefixed($connection);
            $this->prefixChecked = true;
        }

        return $connection;
    }

    /**
     * Go and Rust never prefix queue keys, so neither may we: a prefix would
     * silently split PHP's queues from theirs.
     */
    protected function ensureUnprefixed(Connection $connection): void
    {
        $prefix = null;

        if ($connection instanceof PhpRedisConnection) {
            $prefix = $connection->client()->getOption(\Redis::OPT_PREFIX);
        } elseif (method_exists($client = $connection->client(), 'getOptions')) {
            $prefix = $client->getOptions()->prefix?->getPrefix();
        }

        if (is_string($prefix) && $prefix !== '') {
            throw new LogicException(sprintf(
                'The Redis connection "%s" used by the portable queue has the key prefix "%s". Laravel Go and Laravel Rust don\'t prefix queue keys, so give this connection \'prefix\' => \'\' (see config/database.php).',
                $this->connection ?? 'default', $prefix,
            ));
        }
    }

    public function getRedis(): RedisFactory
    {
        return $this->redis;
    }
}
