<?php

namespace Rosetta\Tests;

use Illuminate\Support\Facades\Redis;
use Rosetta\Queue\LuaScripts;

trait UsesTestRedis
{
    private function useTestRedis(string ...$queues): void
    {
        if (! env('ROSETTA_TEST_REDIS_PORT')) {
            $this->markTestSkipped('Set ROSETTA_TEST_REDIS_PORT to a disposable Redis instance.');
        }

        $redis = Redis::connection('rosetta');
        $this->assertSame(0, $redis->dbsize(), 'Redis test database must be empty. Use a disposable instance.');

        // Only remove the keys these tests create. ForeignWorker owns its random queues.
        $this->beforeApplicationDestroyed(function () use ($redis, $queues) {
            foreach ($queues as $queue) {
                $redis->del(...LuaScripts::keys($queue));
            }
        });
    }
}
