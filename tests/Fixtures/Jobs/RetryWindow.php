<?php

namespace Rosetta\Tests\Fixtures\Jobs;

use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;

final class RetryWindow implements PortableJob
{
    use Portable;

    public const RETRY_FOR = 600;

    public function handle(): void {}
}
