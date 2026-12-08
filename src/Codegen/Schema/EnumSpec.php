<?php

namespace Rosetta\Codegen\Schema;

/**
 * A named string enum.
 */
final class EnumSpec
{
    /**
     * @param  list<string>  $values
     */
    public function __construct(
        public readonly string $name,
        public readonly array $values,
        public readonly ?string $description = null,
    ) {}
}
