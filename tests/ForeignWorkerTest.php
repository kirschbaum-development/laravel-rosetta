<?php

namespace Rosetta\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use LogicException;
use Rosetta\Facades\Rosetta;
use Rosetta\Testing\ForeignWorker;
use Rosetta\Tests\Fixtures\Jobs\TallyWords;
use RuntimeException;

/**
 * Runs ForeignWorker against a stand-in worker (Fixtures/bin/fake-worker.php)
 * and a real Redis (database 15). The real Go and Rust workers are covered by
 * the demo app's parity tests.
 */
class ForeignWorkerTest extends TestCase
{
    use UsesTestRedis;

    private string $binary;

    private string $dump;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTestRedis();

        // The stand-in, as an executable that runs it with this PHP.
        $this->binary = sys_get_temp_dir().'/rosetta-fake-worker-'.bin2hex(random_bytes(4));
        file_put_contents($this->binary, "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/Fixtures/bin/fake-worker.php')." \"\$@\"\n");
        chmod($this->binary, 0755);

        $this->dump = sys_get_temp_dir().'/rosetta-fake-worker-dump-'.bin2hex(random_bytes(4)).'.json';
        $this->beforeApplicationDestroyed(function () {
            @unlink($this->binary);
            @unlink($this->dump);
        });
    }

    public function test_a_job_the_worker_runs_succeeds(): void
    {
        $run = $this->worker('succeed')->run(new TallyWords('one two'))->assertSucceeded();

        $this->assertSame('fake', $run->runner);
        $this->assertSame('tally-words', $run->job);
        $this->assertNotNull($run->id);
        $this->assertStringContainsString('◆ tally-words  12.3ms', $run->output, 'Colors are stripped from the output.');
        $this->assertSame([], Redis::connection('rosetta')->keys('queues:*'), 'The run\'s queue is deleted.');
    }

    public function test_a_job_that_fails_reports_its_error(): void
    {
        $run = $this->worker('fail')->run(new TallyWords('one two'))->assertFailed('The run has no contacts.');

        $this->assertTrue($run->failed());
        $this->assertSame('The run has no contacts.', $run->error());
    }

    public function test_the_last_attempt_decides(): void
    {
        $run = $this->worker('retry-then-succeed')->run(new TallyWords('one two'))->assertSucceeded();

        $this->assertSame([
            ['outcome' => 'retrying', 'error' => 'deadlock detected'],
            ['outcome' => 'succeeded', 'error' => null],
        ], $run->attempts);
    }

    public function test_a_success_with_a_two_unit_duration_is_reported(): void
    {
        $this->worker('long-success')->run(new TallyWords('one two'))->assertSucceeded();
    }

    public function test_retries_and_failures_with_two_unit_durations_keep_their_errors(): void
    {
        $run = $this->worker('long-retry-then-fail')->run(new TallyWords('one two'))->assertFailed('retries exhausted');

        $this->assertSame([
            ['outcome' => 'retrying', 'error' => 'connection lost'],
            ['outcome' => 'failed', 'error' => 'retries exhausted'],
        ], $run->attempts);
    }

    public function test_log_lines_mentioning_the_job_are_not_attempts(): void
    {
        $run = $this->worker('logs-only')->run(new TallyWords('one two'));

        $this->assertSame([], $run->attempts);
        $this->assertNull($run->outcome());
    }

    public function test_a_job_left_on_the_queue_is_unfinished_and_cleaned_up(): void
    {
        $run = $this->worker('leave')->run(new TallyWords('one two'));

        $this->assertSame('unfinished', $run->outcome());
        $this->assertSame(1, $run->remaining);
        $this->assertSame([], Redis::connection('rosetta')->keys('queues:*'));
    }

    public function test_a_crashed_worker_is_a_worker_error(): void
    {
        $run = $this->worker('crash')->run(new TallyWords('one two'));

        $this->assertSame('worker error', $run->outcome());
        $this->assertSame(2, $run->exitCode);
        $this->assertStringContainsString('panic: the worker crashed', $run->output);
    }

    public function test_a_worker_that_runs_too_long_is_stopped_and_cleaned_up(): void
    {
        try {
            $this->worker('hang')->timeout(1)->run(new TallyWords('one two'));
            $this->fail('The run should have timed out.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("The fake worker didn't finish within 1 seconds", $e->getMessage());
        }

        $this->assertSame([], Redis::connection('rosetta')->keys('queues:*'));
    }

    public function test_the_worker_runs_isolated_with_only_the_environment_it_is_given(): void
    {
        putenv('ROSETTA_TEST_SECRET=from-php');
        $_SERVER['DB_CONNECTION'] = 'sqlite';

        try {
            $run = $this->worker('succeed')
                ->environment(['CRM_DATABASE_URL' => 'postgres://127.0.0.1/crm_test', 'CACHE_STORE' => 'array', 'DEBUG' => true])
                ->run(new TallyWords('one two'))
                ->assertSucceeded();
        } finally {
            putenv('ROSETTA_TEST_SECRET');
            unset($_SERVER['DB_CONNECTION']);
        }

        $seen = json_decode((string) file_get_contents($this->dump), true);
        $queue = substr($seen['argv'][2], strlen('--queue='));

        $this->assertSame(['queue:work', 'redis', "--queue={$queue}", '--stop-when-empty'], $seen['argv']);
        $this->assertStringStartsWith('rosetta-test-', $queue);

        // An empty directory, deleted afterwards: no app .env is read.
        $this->assertStringContainsString('rosetta-worker-', $seen['cwd']);
        $this->assertDirectoryDoesNotExist($seen['cwd']);

        // Rosetta's settings, overridden by the test's.
        $redis = config('database.redis.rosetta');
        $this->assertSame("redis://{$redis['host']}:{$redis['port']}", $seen['env']['REDIS_URL']);
        $this->assertSame((string) $redis['database'], $seen['env']['REDIS_DB']);
        $this->assertSame($queue, $seen['env']['REDIS_QUEUE']);
        $this->assertSame('redis', $seen['env']['QUEUE_CONNECTION']);
        $this->assertSame('testing', $seen['env']['APP_ENV']);
        $this->assertStringStartsWith('base64:', $seen['env']['APP_KEY']);
        $this->assertSame('array', $seen['env']['CACHE_STORE']);
        $this->assertSame('postgres://127.0.0.1/crm_test', $seen['env']['CRM_DATABASE_URL']);
        $this->assertSame('true', $seen['env']['DEBUG']);

        // Nothing from the PHP process, except the system's variables.
        $this->assertArrayNotHasKey('ROSETTA_TEST_SECRET', $seen['env']);
        $this->assertArrayNotHasKey('DB_CONNECTION', $seen['env']);
        $this->assertSame(getenv('PATH'), $seen['env']['PATH']);
    }

    public function test_it_refuses_to_run_outside_the_testing_environment(): void
    {
        $this->app['env'] = 'local';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('it only runs when APP_ENV is "testing"');

        $this->worker('succeed')->run(new TallyWords('one two'));
    }

    public function test_it_refuses_to_run_with_the_fake(): void
    {
        Rosetta::fake();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Rosetta::fake() is active');

        $this->worker('succeed')->run(new TallyWords('one two'));
    }

    public function test_it_refuses_shared_databases_the_worker_couldnt_see(): void
    {
        DB::connection('testing')->beginTransaction();

        try {
            $this->worker('succeed')->sharing('testing')->run(new TallyWords('one two'));
            $this->fail('An open transaction should stop the run.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('The [testing] database connection has an open transaction', $e->getMessage());
        } finally {
            DB::connection('testing')->rollBack();
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('in-memory SQLite database');

        $this->worker('succeed')->sharing('testing')->run(new TallyWords('one two'));
    }

    public function test_it_only_dispatches_over_redis(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("the [rosetta-database] queue connection doesn't use the rosetta-redis driver");

        $this->worker('succeed')->connection('rosetta-database')->run(new TallyWords('one two'));
    }

    public function test_binaries_and_apps_are_checked(): void
    {
        // A null binary is ignored, so env('ROSETTA_WORKER_GO') can be unset locally.
        $worker = ForeignWorker::go(__DIR__)->usingBinary(null);
        $this->assertInstanceOf(ForeignWorker::class, $worker);

        try {
            ForeignWorker::executable('/no/such/worker');
            $this->fail('A missing binary should be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("doesn't exist or isn't executable", $e->getMessage());
        }

        try {
            ForeignWorker::go('/no/such/app');
            $this->fail('A missing app should be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("doesn't exist", $e->getMessage());
        }

        $this->expectException(LogicException::class);
        ForeignWorker::executable($this->binary)->inAppDirectory();
    }

    private function worker(string $mode): ForeignWorker
    {
        return ForeignWorker::executable($this->binary, 'fake')
            ->environment(['FAKE_WORKER_MODE' => $mode, 'FAKE_WORKER_DUMP' => $this->dump]);
    }
}
