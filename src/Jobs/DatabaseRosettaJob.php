<?php

namespace Rosetta\Jobs;

use Illuminate\Container\Container;
use Rosetta\Queue\DatabaseRosettaQueue;
use Rosetta\Registry;

class DatabaseRosettaJob extends RosettaJob
{
    public function __construct(
        Container $container,
        protected DatabaseRosettaQueue $database,
        Registry $registry,
        string $raw,
        protected int $rowId,
        int $attempts,
        ?string $connectionName,
        string $queue,
    ) {
        parent::__construct($container, $registry, $raw, $attempts, $connectionName, $queue);
    }

    public function delete()
    {
        parent::delete();

        $this->database->deleteReserved($this->rowId, $this->reservedAttempts);
    }

    public function release($delay = 0)
    {
        parent::release($delay);

        $this->database->releaseReserved($this->rowId, $this->reservedAttempts, (int) $delay);
    }

    /**
     * Extend this job's reservation, for long-running handlers.
     */
    public function renew(): bool
    {
        return $this->database->renewReserved($this->rowId, $this->reservedAttempts);
    }

    public function getJobId()
    {
        return $this->decoded?->id ?? (string) $this->rowId;
    }

    public function getDatabaseQueue(): DatabaseRosettaQueue
    {
        return $this->database;
    }
}
