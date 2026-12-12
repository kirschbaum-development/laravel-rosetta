<?php

namespace Rosetta\Testing;

/**
 * JSON comparison for the testing helpers: object keys in any order, lists
 * in order, and JSON types exact (1 isn't 1.0, {} isn't []).
 *
 * @internal
 */
final class Json
{
    /**
     * PHP data as JSON would decode it with objects: associative arrays
     * become objects, lists stay arrays.
     */
    public static function toObjects(mixed $value): mixed
    {
        return json_decode(self::encode($value));
    }

    /**
     * Pretty JSON with object keys sorted, so equal values encode equally
     * and differences show up as a readable diff.
     */
    public static function canonical(mixed $value): string
    {
        return self::encode(self::sortKeys($value));
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sortKeys(...), $value);
        }

        if (is_object($value)) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            return (object) array_map(self::sortKeys(...), $properties);
        }

        return $value;
    }
}
