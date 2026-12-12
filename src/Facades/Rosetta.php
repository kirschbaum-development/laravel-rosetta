<?php

namespace Rosetta\Facades;

use Illuminate\Support\Facades\Facade;
use Rosetta\Contracts\PortableJob;
use Rosetta\Rosetta as RosettaManager;
use Rosetta\Testing\RosettaFake;

/**
 * @method static \Rosetta\PendingDispatch dispatch(PortableJob $job)
 * @method static \Rosetta\PendingDispatch dispatchNamed(string $name, array $data = [])
 * @method static string push(PortableJob|string $job, array $data = [], ?string $connection = null, ?string $queue = null, \DateTimeInterface|\DateInterval|int|null $delay = null, ?bool $afterCommit = null)
 * @method static void handle(string $name, string $handler)
 * @method static void handleHere(string $class)
 * @method static void assertDispatched(string $job, \Closure|int|null $callback = null)
 * @method static void assertDispatchedOn(string $queue, string $job, \Closure|null $callback = null)
 * @method static void assertDispatchedWithPayload(string $job, array|object $data)
 * @method static void assertNotDispatched(string $job, \Closure|null $callback = null)
 * @method static void assertNothingDispatched()
 * @method static \Rosetta\Registry registry()
 * @method static \Rosetta\Queue\RosettaQueue connection(?string $name = null)
 *
 * @see RosettaManager
 */
class Rosetta extends Facade
{
    /**
     * Record dispatched portable jobs instead of pushing them.
     */
    public static function fake(): RosettaFake
    {
        $fake = new RosettaFake(static::getFacadeRoot());

        static::swap($fake);
        app()->instance(RosettaManager::class, $fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return 'rosetta';
    }
}
