<?php

namespace Rosetta\Exceptions;

use RuntimeException;

/**
 * A PHP worker took a job that the contracts say another application
 * consumes. It fails permanently instead of being silently dropped.
 */
class NotHandledHereException extends RuntimeException
{
    public static function for(string $name, string $consumer): self
    {
        return new self(sprintf(
            'The portable job "%s" is consumed by the "%s" application, not this one. It was probably dispatched to the wrong queue.',
            $name, $consumer,
        ));
    }
}
