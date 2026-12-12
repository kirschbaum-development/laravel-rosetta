<?php

namespace Rosetta\Tests;

use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use Rosetta\Testing\JobRun;
use Rosetta\Testing\PhpWorker;
use Rosetta\Tests\Fixtures\Jobs\PingWorker;
use Rosetta\Tests\Fixtures\Jobs\TallyWords;

class PhpWorkerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TallyWords::reset();
    }

    public function test_it_runs_handle_with_its_dependencies_injected(): void
    {
        $run = PhpWorker::run(new TallyWords('one two three', 2.0))->assertSucceeded();

        $this->assertSame('php', $run->runner);
        $this->assertSame('tally-words', $run->job);
        $this->assertSame([['text' => 'one two three', 'total' => 6.0, 'injected' => true]], TallyWords::$handled);
    }

    public function test_a_failure_calls_failed_and_becomes_the_runs_error(): void
    {
        PhpWorker::run(new TallyWords(''))->assertFailed('There is nothing to count.');

        $this->assertSame(['There is nothing to count.'], TallyWords::$failed);
    }

    public function test_a_portable_job_goes_through_its_payload(): void
    {
        $job = new class(3) implements PortableJob
        {
            use Portable;

            public static ?float $seen = null;

            public function __construct(public float $ratio) {}

            public static function jobName(): string
            {
                return 'ratio.check';
            }

            public function handle(): void
            {
                // fromPayload() built this copy: 3 went over the wire as 3.0.
                self::$seen = $this->ratio;
            }
        };

        PhpWorker::run($job)->assertSucceeded();

        $this->assertSame(3.0, $job::$seen);
    }

    public function test_a_job_without_handle_has_nothing_to_run(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('has no handle() method');

        PhpWorker::run(new PingWorker);
    }

    public function test_assertions_fail_closed(): void
    {
        $cases = [
            'no outcome reported' => new JobRun('go', 'x', 'id', []),
            'unfinished' => new JobRun('go', 'x', 'id', [['outcome' => 'retrying', 'error' => 'try again']], remaining: 1),
            'worker error' => new JobRun('go', 'x', 'id', [['outcome' => 'succeeded', 'error' => null]], exitCode: 1, output: 'panic'),
            'released' => new JobRun('go', 'x', 'id', [['outcome' => 'released', 'error' => null]]),
        ];

        foreach ($cases as $outcome => $run) {
            foreach (['assertSucceeded', 'assertFailed'] as $assertion) {
                try {
                    $run->{$assertion}();
                    $this->fail("{$assertion}() passed for a run whose outcome is: {$outcome}");
                } catch (AssertionFailedError $e) {
                    $this->assertStringContainsString("its outcome was: {$outcome}", $e->getMessage());
                }
            }
        }

        // The last attempt decides: a retry that then succeeded succeeded.
        (new JobRun('go', 'x', 'id', [['outcome' => 'retrying', 'error' => 'a'], ['outcome' => 'succeeded', 'error' => null]]))->assertSucceeded();
    }
}
