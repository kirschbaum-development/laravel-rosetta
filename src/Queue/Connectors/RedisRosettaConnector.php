<?php

namespace Rosetta\Queue\Connectors;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Rosetta\Queue\RedisRosettaQueue;
use Rosetta\Registry;

/**
 * Connects the `rosetta-redis` queue driver:
 *
 *   'rosetta' => [
 *       'driver' => 'rosetta-redis',
 *       'connection' => 'rosetta',   // a Redis connection with 'prefix' => ''
 *       'queue' => 'php',
 *       'retry_after' => 90,      // lease of a reserved job, in seconds
 *       'block_for' => null,
 *       'after_commit' => false,
 *   ],
 */
class RedisRosettaConnector implements ConnectorInterface
{
    public function __construct(
        protected RedisFactory $redis,
        protected Registry $registry,
    ) {}

    public function connect(array $config)
    {
        return new RedisRosettaQueue(
            $this->registry,
            $this->redis,
            $config['connection'] ?? null,
            $config['queue'] ?? $this->registry->app() ?? 'default',
            (int) ($config['retry_after'] ?? 90),
            isset($config['block_for']) ? (int) $config['block_for'] : null,
            $config['after_commit'] ?? false,
        );
    }
}
