<?php

namespace Rosetta\Tests\Fixtures\Jobs;

use Rosetta\Concerns\Dispatchable;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;

final class PingWorker implements PortableJob
{
    use Dispatchable, Portable;

    public const NAME = 'workers.ping';

    public function __construct(public readonly string $message = 'hi') {}
}
