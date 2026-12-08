<?php

namespace Rosetta\Codegen\Schema;

/**
 * One field of a job or object type. The wire name is snake_case; each
 * language derives its own identifier from it.
 */
final class FieldSpec
{
    public function __construct(
        public readonly string $name,
        public readonly TypeRef $type,
        public readonly bool $required,
        public readonly ?string $description = null,
    ) {}
}
