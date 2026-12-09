<?php

namespace Rosetta\Tests\Fixtures\Support;

final class Scorer
{
    public function score(string $name): float
    {
        // Weights is in this namespace: rosetta:port finds it without an import.
        return strlen($name) * Weights::LETTER;
    }
}
