<?php

namespace Rosetta\Queue\Connectors;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Rosetta\Queue\DatabaseRosettaQueue;
use Rosetta\Registry;

/**
 * Connects the `rosetta-database` queue driver:
 *
 *   'rosetta-database' => [
 *       'driver' => 'rosetta-database',
 *       'connection' => 'rosetta',   // the database shared with the Go/Rust apps
 *       'table' => 'jobs',        // created by `php artisan rosetta:table`
 *       'queue' => 'php',
 *       'retry_after' => 90,
 *       'after_commit' => false,
 *   ],
 */
class DatabaseRosettaConnector implements ConnectorInterface
{
    public function __construct(
        protected ConnectionResolverInterface $connections,
        protected Registry $registry,
    ) {}

    public function connect(array $config)
    {
        return new DatabaseRosettaQueue(
            $this->registry,
            $this->connections->connection($config['connection'] ?? null),
            $config['table'] ?? 'jobs',
            $config['queue'] ?? $this->registry->app() ?? 'default',
            (int) ($config['retry_after'] ?? 90),
            $config['after_commit'] ?? false,
        );
    }
}
