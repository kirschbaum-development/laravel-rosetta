<?php

namespace Rosetta\Concerns;

use Rosetta\PendingDispatch;
use Rosetta\Rosetta;

/**
 * Lets a generated portable job dispatch itself:
 *
 *   ProcessPodcast::dispatch(podcastId: 42, language: Language::En);
 */
trait Dispatchable
{
    public static function dispatch(mixed ...$arguments): PendingDispatch
    {
        return app(Rosetta::class)->dispatch(new static(...$arguments));
    }

    /**
     * Dispatch the job if the given condition is truthy.
     */
    public static function dispatchIf(mixed $condition, mixed ...$arguments): ?PendingDispatch
    {
        return value($condition) ? static::dispatch(...$arguments) : null;
    }
}
