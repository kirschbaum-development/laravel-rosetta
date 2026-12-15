<?php

namespace Rosetta\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Rosetta\Registry;
use Rosetta\RosettaServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [RosettaServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('rosetta.manifest', null);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);

        $app['config']->set('database.redis.client', 'phpredis');
        $app['config']->set('database.redis.options.prefix', 'should-not-apply-');
        $app['config']->set('database.redis.rosetta', [
            'host' => env('ROSETTA_TEST_REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('ROSETTA_TEST_REDIS_PORT', 6379),
            'database' => env('ROSETTA_TEST_REDIS_DB', 15),
            'prefix' => '',
        ]);
        $app['config']->set('database.redis.prefixed', [
            'host' => env('ROSETTA_TEST_REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('ROSETTA_TEST_REDIS_PORT', 6379),
            'database' => env('ROSETTA_TEST_REDIS_DB', 15),
            'prefix' => 'app-',
        ]);

        $app['config']->set('queue.connections.rosetta', [
            'driver' => 'rosetta-redis',
            'connection' => 'rosetta',
            'queue' => 'php',
            'retry_after' => 90,
        ]);
        $app['config']->set('queue.connections.rosetta-database', [
            'driver' => 'rosetta-database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'php',
            'retry_after' => 90,
        ]);
        $app['config']->set('rosetta.connection', 'rosetta');
        $app['config']->set('queue.failed.driver', 'null');
    }

    protected function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    protected function fixture(string $name): string
    {
        return trim((string) file_get_contents(__DIR__.'/Fixtures/payloads/'.$name.'.json'));
    }
}
