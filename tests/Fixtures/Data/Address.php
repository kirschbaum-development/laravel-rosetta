<?php

namespace Rosetta\Tests\Fixtures\Data;

use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableData;

final class Address implements PortableData
{
    use Portable;

    public function __construct(
        public readonly string $city,
        public readonly ?string $postalCode = null,
    ) {}
}
