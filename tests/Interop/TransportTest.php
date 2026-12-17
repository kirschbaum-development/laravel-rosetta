<?php

namespace Rosetta\Tests\Interop;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Rosetta\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * Run explicitly with a native transport probe and disposable services.
 * The normal package suite doesn't need either foreign toolchain.
 */
final class TransportTest extends TestCase
{
    public static function drivers(): array
    {
        return [['redis', 'rosetta'], ['database', 'rosetta-database']];
    }

    #[DataProvider('drivers')]
    public function test_both_directions(string $driver, string $connection): void
    {
        $probe = getenv('ROSETTA_PROBE');
        $this->assertTrue($probe && is_executable($probe), 'Set ROSETTA_PROBE to an executable probe.');
        $queue = 'interop-'.Str::uuid();
        $run = fn (string $operation) => (new Process([$probe, $driver, $operation, $queue]))->mustRun();

        if ($driver === 'database') {
            $this->createTable();
        } else {
            $this->assertNotEmpty(getenv('REDIS_URL'));
            config(['database.redis.rosetta' => ['url' => getenv('REDIS_URL'), 'prefix' => '', 'database' => 0]]);
        }

        $transport = Queue::connection($connection);
        $future = $transport->later(3600, 'interop.ping', ['run_id' => 43], $queue);
        $transport->push('interop.ping', ['run_id' => 42], $queue);
        $run('pop');
        $this->assertSame(1, $transport->size($queue), 'Only the future job should remain.');
        $this->assertSame(1, $transport->delayedSize($queue));
        $this->travel(3601)->seconds(function () use ($transport, $queue, $future) {
            $job = $transport->pop($queue);
            $this->assertNotNull($job);
            $this->assertSame($future, $job->uuid());
            $job->delete();
        });

        // Dispatch in the past so the real worker sees a due delayed job without a sleep.
        $this->travel(-60)->seconds(function () use ($transport, $queue) {
            $transport->later(30, 'interop.ping', ['run_id' => 42], $queue);
            $this->assertSame(1, $transport->delayedSize($queue));
        });
        $run('pop');
        $this->assertSame(0, $transport->size($queue));

        // Native database workers changed their locking strategy in 0.3.
        // A live PHP reservation must be skipped, even if it's first in line.
        $id = $transport->push('interop.ping', ['run_id' => 43], $queue);
        $held = $transport->pop($queue);
        $this->assertSame($id, $held->uuid());
        $transport->push('interop.ping', ['run_id' => 42], $queue);
        $run('pop');
        $this->assertSame(1, $transport->reservedSize($queue));
        $this->assertTrue($held->renew());
        $held->delete();
        $this->assertSame(0, $transport->size($queue));

        $run('push');
        $job = $transport->pop($queue);
        $this->assertNotNull($job);
        $this->assertSame('interop.ping', $job->getName());
        $this->assertSame(['run_id' => 42], $job->portablePayload()->dataArray());
        $this->assertSame(1, $job->attempts());
        $this->travel(60)->seconds();
        $this->assertTrue($job->renew());
        $this->travel(40)->seconds();
        $this->assertNull($transport->pop($queue), 'Renewal must extend the original 90-second reservation.');
        $job->release(0);
        $retry = $transport->pop($queue);
        $this->assertNotNull($retry);
        $this->assertSame($job->uuid(), $retry->uuid());
        $this->assertSame(2, $retry->attempts());
        $this->assertFalse($job->renew(), 'An earlier attempt must not extend a new reservation.');
        $retry->delete();
        $this->assertSame(0, $transport->size($queue));
    }

    private function createTable(): void
    {
        $this->assertNotEmpty(getenv('DATABASE_URL'));
        config([
            'database.connections.shared' => ['driver' => 'pgsql', 'url' => getenv('DATABASE_URL')],
            'queue.connections.rosetta-database.connection' => 'shared',
        ]);
        $this->assertStringEndsWith('_test', DB::connection('shared')->getDatabaseName());

        // Exercise the same migration a package user installs, outside the host app.
        $path = sys_get_temp_dir().'/rosetta-'.Str::uuid();
        File::makeDirectory($path.'/migrations', recursive: true);
        try {
            $this->app->useDatabasePath($path);
            $this->artisan('rosetta:table', ['--connection' => 'shared'])->assertSuccessful();
            $migration = require File::files($path.'/migrations')[0]->getPathname();
            $migration->up();
            $this->beforeApplicationDestroyed(fn () => $migration->down());
        } finally {
            File::deleteDirectory($path);
        }
    }
}
