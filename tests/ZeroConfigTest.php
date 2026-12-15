<?php

namespace Rosetta\Tests;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Orchestra\Testbench\TestCase as Orchestra;
use Rosetta\Queue\RedisRosettaQueue;
use Rosetta\RosettaServiceProvider;
use Rosetta\Tests\Fixtures\Handlers\ProcessThingHandler;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;
use Rosetta\Tests\Fixtures\Manifest;

/**
 * Installing the package must need no queue or Redis configuration: only the
 * same REDIS_URL / REDIS_DB the Go and Rust apps use.
 */
class ZeroConfigTest extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [RosettaServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // A stock Laravel Redis configuration, including its global key prefix.
        $app['config']->set('database.redis.client', 'phpredis');
        $app['config']->set('database.redis.options.prefix', 'laravel-database-');
        $app['config']->set('database.redis.default', [
            'host' => env('ROSETTA_TEST_REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('ROSETTA_TEST_REDIS_PORT', 6379),
            'database' => env('ROSETTA_TEST_REDIS_DB', 15),
        ]);
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('rosetta.manifest', Manifest::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        try {
            Redis::connection('rosetta')->ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis is not available: '.$e->getMessage());
        }

        Redis::connection('rosetta')->flushdb();
        ProcessThingHandler::reset();
    }

    public function test_the_portable_connection_exists_without_configuration(): void
    {
        $queue = Queue::connection('rosetta');

        $this->assertInstanceOf(RedisRosettaQueue::class, $queue);
        $this->assertSame('php', $queue->getQueue(null), 'the worker reads the queue named after this app in rosetta.json');
        $this->assertSame('', config('database.redis.rosetta.prefix'));
        $this->assertSame(config('database.redis.default.database'), config('database.redis.rosetta.database'), 'same Redis database as the app');
        $this->assertFalse(config()->has('queue.connections.rosetta-database'), 'the database queue is opt-in');
    }

    public function test_jobs_round_trip_through_unprefixed_keys(): void
    {
        ProcessThing::dispatch(thingId: 1, tags: ['a']);

        $this->assertSame(1, Redis::connection('rosetta')->llen('queues:{php}'));

        // No --queue: the worker reads this app's queue, then goes idle cleanly.
        $this->artisan('queue:work', ['connection' => 'rosetta', '--stop-when-empty' => true])->assertSuccessful();

        $this->assertSame('php', config('queue.connections.rosetta.queue'));
        $this->assertCount(1, ProcessThingHandler::$handled);
        $this->assertSame(0, Redis::connection('rosetta')->exists('queues:{php}'));
    }

    public function test_the_database_queue_is_defined_when_a_shared_connection_is_named(): void
    {
        $this->refreshApplicationWithDatabaseQueue();

        $this->assertSame([
            'driver' => 'rosetta-database',
            'connection' => 'shared',
            'table' => 'jobs',
            'queue' => 'php',
            'retry_after' => 90,
            'after_commit' => false,
        ], config('queue.connections.rosetta-database'));
    }

    protected function refreshApplicationWithDatabaseQueue(): void
    {
        $this->app['config']->set('rosetta.database.connection', 'shared');

        (new class($this->app) extends RosettaServiceProvider
        {
            public function defaults(): void
            {
                $this->registerDefaultConnections();
            }
        })->defaults();
    }
}
