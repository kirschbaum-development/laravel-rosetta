<?php

namespace Rosetta\Exceptions;

use RuntimeException;

/**
 * A worker took a job whose name this application doesn't know. This mirrors
 * Laravel Go's UnknownJobError and Laravel Rust's "no job named" error: the
 * job fails permanently, without retries, because a retry can't help.
 */
class UnknownJobException extends RuntimeException
{
    public static function named(string $name): self
    {
        return new self(sprintf(
            'No portable job named "%s" is registered in this application. Run `php artisan rosetta:generate` or check that the job was routed to the right queue.',
            $name,
        ));
    }
}
