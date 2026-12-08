<?php

namespace Rosetta\Contracts;

use Rosetta\Exceptions\InvalidPayloadException;

/**
 * A value that crosses language boundaries as plain JSON: a portable job, or
 * one of the object types its data contains.
 */
interface PortableData
{
    /**
     * The value in its wire shape (snake_case keys, JSON-native values).
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array;

    /**
     * Build the value from its wire shape.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidPayloadException
     */
    public static function fromPayload(array $data): static;
}
