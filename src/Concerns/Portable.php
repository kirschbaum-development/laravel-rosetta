<?php

namespace Rosetta\Concerns;

use Illuminate\Support\Str;
use Rosetta\Support\PayloadMapper;

/**
 * Implements PortableJob (or PortableData) from the class itself, so an
 * existing job only needs its constructor:
 *
 *   final class FindDuplicateContacts implements PortableJob
 *   {
 *       use Portable;
 *
 *       public string $queue = 'go';
 *
 *       public function __construct(public int $runId, public float $threshold = 0.93) {}
 *   }
 *
 * - jobName(): the NAME constant, or the class name in kebab case
 *   ("find-duplicate-contacts"). Set NAME if the class may be renamed.
 * - toPayload() / fromPayload(): one snake_case key per constructor parameter,
 *   cast and checked by the parameter's type.
 * - dispatch(): from Dispatchable, so `use Portable` is all a job needs.
 */
trait Portable
{
    use Dispatchable;

    public static function jobName(): string
    {
        return defined(static::class.'::NAME')
            ? constant(static::class.'::NAME')
            : Str::kebab(class_basename(static::class));
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return PayloadMapper::toPayload($this);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromPayload(array $data): static
    {
        return PayloadMapper::fromPayload(static::class, $data);
    }
}
