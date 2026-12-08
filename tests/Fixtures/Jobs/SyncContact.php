<?php

namespace Rosetta\Tests\Fixtures\Jobs;

use Carbon\CarbonImmutable;
use Rosetta\Concerns\Dispatchable;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use Rosetta\Tests\Fixtures\Data\Address;
use Rosetta\Tests\Fixtures\Data\Channel;

/**
 * An existing job made portable with the Portable trait: no contract, and no
 * hand-written jobName(), toPayload() or fromPayload().
 */
final class SyncContact implements PortableJob
{
    use Dispatchable, Portable;

    public const QUEUE = 'go';

    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        public readonly int $contactId,
        public readonly Channel $channel,
        public readonly Address $address,
        public readonly ?CarbonImmutable $since = null,
        public readonly array $tags = [],
        public readonly float $score = 0.5,
        public readonly bool $force = false,
    ) {}
}
