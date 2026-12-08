<?php

namespace Rosetta\Tests\Fixtures\Handlers;

use Rosetta\Jobs\RosettaJob;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;
use RuntimeException;
use Throwable;

class ProcessThingHandler
{
    /** @var list<array{job: ProcessThing, attempt: int}> */
    public static array $handled = [];

    /** @var list<array{job: ProcessThing, error: string}> */
    public static array $failed = [];

    public static bool $throw = false;

    public function handle(ProcessThing $job, RosettaJob $queueJob): void
    {
        if (static::$throw) {
            throw new RuntimeException('boom');
        }

        static::$handled[] = ['job' => $job, 'attempt' => $queueJob->attempts()];
    }

    public function failed(ProcessThing $job, Throwable $exception): void
    {
        static::$failed[] = ['job' => $job, 'error' => $exception->getMessage()];
    }

    public static function reset(): void
    {
        static::$handled = [];
        static::$failed = [];
        static::$throw = false;
    }
}
