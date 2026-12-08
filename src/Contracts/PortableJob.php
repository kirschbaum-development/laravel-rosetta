<?php

namespace Rosetta\Contracts;

/**
 * A job whose payload is plain JSON, so that Laravel PHP, Laravel Go, and
 * Laravel Rust can all dispatch and process it.
 *
 * Implement it by hand with the Portable trait, which derives the name and
 * the payload from the class, or generate the class from a contract with
 * `php artisan rosetta:generate`.
 */
interface PortableJob extends PortableData
{
    /**
     * The stable, language-neutral job name, such as "podcasts.process".
     */
    public static function jobName(): string;
}
