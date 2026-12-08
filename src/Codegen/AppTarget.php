<?php

namespace Rosetta\Codegen;

/**
 * An application (or type-only target) to generate code for.
 */
final class AppTarget
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly string $name,
        public readonly string $language,
        public readonly string $path,
        public readonly array $options = [],
    ) {}

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }
}
