<?php

declare(strict_types=1);

namespace Rosetta\Support;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Rosetta\Contracts\PortableData;
use Rosetta\Exceptions\InvalidPayloadException;
use Throwable;
use TypeError;
use ValueError;

/**
 * Strict readers for generated portable classes. Each caster takes the raw
 * JSON value and its path (for error messages) and returns a PHP value, or
 * throws InvalidPayloadException so the job fails without retrying.
 */
final class Field
{
    /**
     * Read a required field.
     *
     * @template T
     *
     * @param  array<string, mixed>  $data
     * @param  callable(mixed, string): T  $cast
     * @return T
     */
    public static function required(array $data, string $key, callable $cast, string $path = ''): mixed
    {
        $path = self::path($path, $key);

        if (! array_key_exists($key, $data) || $data[$key] === null) {
            throw InvalidPayloadException::missing($path);
        }

        return $cast($data[$key], $path);
    }

    /**
     * Read an optional field: absent and null both read as null.
     *
     * @template T
     *
     * @param  array<string, mixed>  $data
     * @param  callable(mixed, string): T  $cast
     * @return T|null
     */
    public static function optional(array $data, string $key, callable $cast, string $path = ''): mixed
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        return $cast($data[$key], self::path($path, $key));
    }

    public static function int(mixed $value, string $path): int
    {
        // PHP_INT_MAX rounds up as a double on 64-bit PHP. Use the exact,
        // exclusive upper bound instead, while still accepting 3.0 and MIN.
        if (is_float($value) && $value >= PHP_INT_MIN && $value < -PHP_INT_MIN && floor($value) === $value) {
            return (int) $value;
        }

        return is_int($value) ? $value : throw InvalidPayloadException::field($path, 'an integer', $value);
    }

    public static function float(mixed $value, string $path): float
    {
        return is_int($value) || (is_float($value) && is_finite($value))
            ? (float) $value
            : throw InvalidPayloadException::field($path, 'a finite number', $value);
    }

    public static function string(mixed $value, string $path): string
    {
        return is_string($value) ? $value : throw InvalidPayloadException::field($path, 'a string', $value);
    }

    public static function bool(mixed $value, string $path): bool
    {
        return is_bool($value) ? $value : throw InvalidPayloadException::field($path, 'a boolean', $value);
    }

    /**
     * Parse an RFC 3339 timestamp, as Go's time.Time and Rust's Timestamp
     * write them (any offset, up to nanosecond precision).
     */
    public static function dateTime(mixed $value, string $path): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,9})?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/i', $value)) {
            throw InvalidPayloadException::field($path, 'an RFC 3339 date-time string', $value);
        }

        // PHP keeps microseconds; trim nanosecond fractions written by Go/Rust.
        $value = preg_replace('/(\.\d{6})\d+/', '$1', $value);

        try {
            $date = CarbonImmutable::parse($value);
        } catch (Throwable $e) {
            throw new InvalidPayloadException("The job data field \"{$path}\" is not a valid date-time: {$e->getMessage()}", previous: $e);
        }

        // PHP silently normalizes impossible calendar dates (e.g. February 30).
        if ($date->format('Y-m-d') !== substr($value, 0, 10)) {
            throw InvalidPayloadException::field($path, 'an RFC 3339 date-time string', $value);
        }

        return $date->utc();
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T
     */
    public static function enum(mixed $value, string $path, string $enum): BackedEnum
    {
        if (! is_string($value) && ! is_int($value)) {
            throw InvalidPayloadException::field($path, 'one of the '.class_basename($enum).' values', $value);
        }

        try {
            return $enum::from($value);
        } catch (TypeError|ValueError) {
            $allowed = implode(', ', array_map(fn (BackedEnum $case) => json_encode($case->value), $enum::cases()));

            throw new InvalidPayloadException("The job data field \"{$path}\" must be one of {$allowed}, ".json_encode($value).' given.');
        }
    }

    /**
     * @template T of PortableData
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function object(mixed $value, string $path, string $class): PortableData
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            throw InvalidPayloadException::field($path, 'an object', $value);
        }

        try {
            return $class::fromPayload($value);
        } catch (InvalidPayloadException $e) {
            // Prefix nested field paths with this field's path.
            throw new InvalidPayloadException(str_replace('field "', "field \"{$path}.", $e->getMessage()), previous: $e);
        }
    }

    /**
     * @template T
     *
     * @param  callable(mixed, string): T  $cast
     * @return list<T>
     */
    public static function list(mixed $value, string $path, callable $cast): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw InvalidPayloadException::field($path, 'a list', $value);
        }

        $items = [];

        foreach ($value as $index => $item) {
            if ($item === null) {
                throw InvalidPayloadException::missing("{$path}[{$index}]");
            }

            $items[] = $cast($item, "{$path}[{$index}]");
        }

        return $items;
    }

    /**
     * Write a date-time exactly as Go (time.RFC3339Nano) and Rust (jiff)
     * write one: RFC 3339 in UTC, without trailing zeros in the fraction.
     */
    public static function formatDateTime(?DateTimeInterface $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = CarbonImmutable::instance($value)->utc();
        $fraction = rtrim($value->format('u'), '0');

        return $value->format('Y-m-d\TH:i:s').($fraction === '' ? '' : '.'.$fraction).'Z';
    }

    private static function path(string $prefix, string $key): string
    {
        return $prefix === '' ? $key : "{$prefix}.{$key}";
    }
}
