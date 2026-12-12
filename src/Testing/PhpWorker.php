<?php

namespace Rosetta\Testing;

use LogicException;
use Rosetta\Contracts\PortableJob;
use Throwable;

/**
 * Runs a job's PHP implementation in the test's process, the way a queue
 * worker would: handle() through the container, so its dependencies are
 * injected, and failed() when it throws. It's the reference side of a parity
 * test:
 *
 *   PhpWorker::run(new FindDuplicateContacts($phpRunId))->assertSucceeded();
 *   ForeignWorker::go(base_path('../go'))->run(new FindDuplicateContacts($goRunId))->assertSucceeded();
 *
 * A portable job first goes through its payload (toPayload(), JSON,
 * fromPayload()), so the PHP side reads exactly what the foreign worker
 * receives. Any other job, such as the original ShouldQueue class kept as a
 * reference, runs as it is.
 *
 * It's one attempt: no retries, backoff or timeout. The job's exception
 * doesn't escape: it's the run's error.
 */
final class PhpWorker
{
    public static function run(object $job): JobRun
    {
        if (! method_exists($job, 'handle')) {
            throw new LogicException($job::class.' has no handle() method, so there is no PHP implementation to run. Keep the PHP handle() while you compare it with the Go or Rust port.');
        }

        $name = $job instanceof PortableJob ? $job::jobName() : $job::class;
        $job = $job instanceof PortableJob ? self::throughPayload($job) : $job;

        try {
            app()->call([$job, 'handle']);
        } catch (Throwable $e) {
            if (method_exists($job, 'failed')) {
                $job->failed($e);
            }

            return new JobRun('php', $name, null, [['outcome' => 'failed', 'error' => $e->getMessage()]]);
        }

        return new JobRun('php', $name, null, [['outcome' => 'succeeded', 'error' => null]]);
    }

    private static function throughPayload(PortableJob $job): PortableJob
    {
        $data = json_decode(json_encode($job->toPayload(), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), true);

        return $job::fromPayload(is_array($data) ? $data : []);
    }
}
