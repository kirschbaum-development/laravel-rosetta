<?php

namespace Rosetta\Codegen\Schema;

/**
 * The type of a field: a scalar, a named enum or object, or a list.
 */
final class TypeRef
{
    public const STRING = 'string';

    public const INT = 'int';

    public const FLOAT = 'float';

    public const BOOL = 'bool';

    public const DATETIME = 'datetime';

    public const ENUM = 'enum';

    public const OBJECT = 'object';

    public const LIST = 'list';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $name = null,
        public readonly ?TypeRef $items = null,
    ) {}

    public static function scalar(string $kind): self
    {
        return new self($kind);
    }

    public static function enum(string $name): self
    {
        return new self(self::ENUM, $name);
    }

    public static function object(string $name): self
    {
        return new self(self::OBJECT, $name);
    }

    public static function list(TypeRef $items): self
    {
        return new self(self::LIST, items: $items);
    }

    public function isScalar(): bool
    {
        return in_array($this->kind, [self::STRING, self::INT, self::FLOAT, self::BOOL], true);
    }

    /**
     * Whether this type (or anything it contains) is the given kind.
     */
    public function uses(string $kind): bool
    {
        return $this->kind === $kind || ($this->items?->uses($kind) ?? false);
    }
}
