<?php

namespace Rosetta\Exceptions;

use RuntimeException;

/**
 * The payload can't be read: it isn't v1 JSON, or its data doesn't match the
 * job's contract. Jobs failing with this exception are not retried.
 */
class InvalidPayloadException extends RuntimeException
{
    public static function field(string $path, string $expectation, mixed $actual): self
    {
        return new self(sprintf(
            'The job data field "%s" must be %s, %s given.',
            $path, $expectation, get_debug_type($actual),
        ));
    }

    public static function missing(string $path): self
    {
        return new self(sprintf('The job data field "%s" is required.', $path));
    }
}
