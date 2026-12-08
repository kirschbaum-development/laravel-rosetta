<?php

namespace Rosetta\Queue;

/**
 * The Redis scripts of the portable queue protocol.
 *
 * These are ported verbatim from Laravel Go (go.laravel.com v0.2.0,
 * queue/redisqueue/redisqueue.go); Laravel Rust 0.2 runs equivalent scripts.
 * Every queue keeps its data under keys sharing a {name} hash tag:
 *
 *   queues:{name}           list of available job IDs in FIFO order
 *   queues:{name}:delayed   sorted set of delayed job IDs scored by due time (ms)
 *   queues:{name}:reserved  sorted set of reserved job IDs scored by lease expiry (ms)
 *   queues:{name}:payloads  hash mapping job ID to raw payload
 *   queues:{name}:attempts  hash mapping job ID to reservation count
 *   queues:{name}:notify    list of notification tokens for blocking workers
 *
 * KEYS are always the six keys above, in that order.
 */
final class LuaScripts
{
    private const KEYS = <<<'LUA'
local available, delayed, reserved = KEYS[1], KEYS[2], KEYS[3]
local payloads, attempts, notify = KEYS[4], KEYS[5], KEYS[6]

LUA;

    /**
     * ARGV: member id, payload, [available at (ms)].
     */
    public static function push(): string
    {
        return self::KEYS.<<<'LUA'
redis.call('hset', payloads, ARGV[1], ARGV[2])
if ARGV[3] then
	redis.call('zadd', delayed, ARGV[3], ARGV[1])
else
	redis.call('rpush', available, ARGV[1])
	redis.call('rpush', notify, 1)
end
LUA;
    }

    /**
     * ARGV: now (ms). Returns {pending, delayed, reserved, first pending payload}.
     */
    public static function sizes(): string
    {
        return self::KEYS.<<<'LUA'
local due = redis.call('zcount', delayed, '-inf', ARGV[1])
local lapsed = redis.call('zcount', reserved, '-inf', ARGV[1])
local first = redis.call('lindex', available, 0)
return {
	redis.call('llen', available) + due + lapsed,
	redis.call('zcard', delayed) - due,
	redis.call('zcard', reserved) - lapsed,
	first and redis.call('hget', payloads, first) or false,
}
LUA;
    }

    /**
     * ARGV: now (ms), lease expiry (ms), whether a notify token was already
     * popped by a blocking wait ('1' or '0'). Returns {id, attempts, payload}.
     */
    public static function reserve(): string
    {
        return self::KEYS.<<<'LUA'
local due = redis.call('zrangebyscore', delayed, '-inf', ARGV[1], 'limit', 0, 100)
if #due > 0 then
	redis.call('zremrangebyrank', delayed, 0, #due - 1)
	for _, id in ipairs(due) do
		redis.call('rpush', available, id)
		redis.call('rpush', notify, 1)
	end
end

local id = redis.call('zrangebyscore', reserved, '-inf', ARGV[1], 'limit', 0, 1)[1]
if not id then
	id = redis.call('lpop', available)
	if not id then
		redis.call('del', notify)
		return false
	end
	if ARGV[3] ~= '1' then
		redis.call('lpop', notify)
	end
end

redis.call('zadd', reserved, ARGV[2], id)
return {id, redis.call('hincrby', attempts, id, 1), redis.call('hget', payloads, id)}
LUA;
    }

    /**
     * Stops a script unless the job is still reserved with the attempts the
     * worker read, so a worker whose reservation lapsed leaves it alone.
     */
    private const OWNED = <<<'LUA'
if redis.call('hget', attempts, ARGV[1]) ~= ARGV[2] or not redis.call('zscore', reserved, ARGV[1]) then
	return 0
end

LUA;

    /**
     * ARGV: member id, attempts, new lease expiry (ms).
     */
    public static function renew(): string
    {
        return self::KEYS.self::OWNED.<<<'LUA'
redis.call('zadd', reserved, ARGV[3], ARGV[1])
return 1
LUA;
    }

    /**
     * ARGV: member id, attempts.
     */
    public static function remove(): string
    {
        return self::KEYS.self::OWNED.<<<'LUA'
redis.call('zrem', reserved, ARGV[1])
redis.call('hdel', payloads, ARGV[1])
redis.call('hdel', attempts, ARGV[1])
return 1
LUA;
    }

    /**
     * ARGV: member id, attempts, [available at (ms)].
     */
    public static function release(): string
    {
        return self::KEYS.self::OWNED.<<<'LUA'
redis.call('zrem', reserved, ARGV[1])
if ARGV[3] then
	redis.call('zadd', delayed, ARGV[3], ARGV[1])
else
	redis.call('rpush', available, ARGV[1])
	redis.call('rpush', notify, 1)
end
return 1
LUA;
    }

    /**
     * Returns the number of jobs that were pending, delayed, or reserved.
     */
    public static function clear(): string
    {
        return self::KEYS.<<<'LUA'
local count = redis.call('llen', available) + redis.call('zcard', delayed) + redis.call('zcard', reserved)
redis.call('del', available, delayed, reserved, payloads, attempts, notify)
return count
LUA;
    }

    /**
     * The six keys of a queue, in script order.
     *
     * @return list<string>
     */
    public static function keys(string $queue): array
    {
        $base = 'queues:{'.$queue.'}';

        return [$base, $base.':delayed', $base.':reserved', $base.':payloads', $base.':attempts', $base.':notify'];
    }
}
