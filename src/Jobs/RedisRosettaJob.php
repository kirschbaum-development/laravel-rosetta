<?php

namespace Rosetta\Jobs;

use Illuminate\Container\Container;
use Rosetta\Queue\RedisRosettaQueue;
use Rosetta\Registry;

class RedisRosettaJob extends RosettaJob
{
    public function __construct(
        Container $container,
        protected RedisRosettaQueue $redis,
        Registry $registry,
        string $raw,
        protected string $memberId,
        int $attempts,
        ?string $connectionName,
        string $queue,
    ) {
        parent::__construct($container, $registry, $raw, $attempts, $connectionName, $queue);
    }

    public function delete()
    {
        parent::delete();

        $this->redis->deleteReserved($this->queue, $this->memberId, $this->reservedAttempts);
    }

    public function release($delay = 0)
    {
        parent::release($delay);

        $this->redis->releaseReserved($this->queue, $this->memberId, $this->reservedAttempts, (int) $delay);
    }

    /**
     * Extend this job's reservation, for long-running handlers.
     */
    public function renew(): bool
    {
        return $this->redis->renewReserved($this->queue, $this->memberId, $this->reservedAttempts);
    }

    public function getJobId()
    {
        return $this->decoded?->id ?? $this->memberId;
    }

    public function getRedisQueue(): RedisRosettaQueue
    {
        return $this->redis;
    }
}
