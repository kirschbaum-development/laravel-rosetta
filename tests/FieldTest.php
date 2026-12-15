<?php

namespace Rosetta\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rosetta\Exceptions\InvalidPayloadException;
use Rosetta\Support\Field;
use Rosetta\Tests\Fixtures\Data\Address;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;

class FieldTest extends TestCase
{
    public static function invalidFields(): iterable
    {
        yield 'integer upper bound' => ['int', -PHP_INT_MIN];
        yield 'integer underflow' => ['int', (float) PHP_INT_MIN * 2];
        yield 'positive infinity' => ['float', INF];
        yield 'negative infinity' => ['float', -INF];
        yield 'not a number' => ['float', NAN];
        yield 'numeric string' => ['enum', '1', IntCode::class];
        yield 'non-numeric string' => ['enum', 'abc', IntCode::class];
        yield 'wrong integer' => ['enum', 2, IntCode::class];
        yield 'integer for string enum' => ['enum', 1, StringCode::class];
        yield 'whole float for enum' => ['enum', 1.0, IntCode::class];
        yield 'invalid leap day' => ['dateTime', '2025-02-29T00:00:00Z'];
        yield 'zero day' => ['dateTime', '2026-01-00T00:00:00Z'];
        yield 'hour overflow' => ['dateTime', '2026-01-01T24:00:00Z'];
        yield 'second overflow' => ['dateTime', '2026-01-01T00:00:60Z'];
        yield 'offset hour overflow' => ['dateTime', '2026-01-01T00:00:00+24:00'];
        yield 'offset minute overflow' => ['dateTime', '2026-01-01T00:00:00-01:60'];
        yield 'excess precision' => ['dateTime', '2026-01-01T00:00:00.1234567890Z'];
        yield 'trailing newline' => ['dateTime', "2026-01-01T00:00:00Z\n"];
        yield 'list for object' => ['object', ['Lisbon'], Address::class];
        yield 'sparse list' => ['list', [1 => 'tag'], Field::string(...)];
        yield 'object for list' => ['list', ['city' => 'Lisbon'], Field::string(...)];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_fields_fail_permanently(string $reader, mixed $value, mixed ...$args): void
    {
        $this->expectException(InvalidPayloadException::class);
        $this->expectExceptionMessage('field "item"');
        Field::$reader($value, 'item', ...$args);
    }

    public function test_exact_integer_limits_and_enum_backings_are_valid(): void
    {
        $this->assertSame(PHP_INT_MAX, Field::int(PHP_INT_MAX, 'n'));
        $this->assertSame(PHP_INT_MIN, Field::int((float) PHP_INT_MIN, 'n'));
        $this->assertSame(IntCode::One, Field::enum(1, 'code', IntCode::class));
        $this->assertSame(StringCode::One, Field::enum('1', 'code', StringCode::class));
    }

    public function test_go_and_rust_timestamps_are_read_to_the_microsecond(): void
    {
        foreach ([
            '2026-12-04T10:30:00.123456789Z',   // Go, nanoseconds
            '2026-12-04T10:30:00.123456Z',      // Rust (jiff)
            '2026-12-04T07:30:00.123456-03:00', // any offset
        ] as $value) {
            $this->assertSame('2026-12-04 10:30:00.123456', Field::dateTime($value, 'at')->format('Y-m-d H:i:s.u'), $value);
        }

        $this->assertSame('2024-02-28T23:00:00Z', Field::formatDateTime(Field::dateTime('2024-02-29T00:00:00+01:00', 'at')));
    }

    public function test_timestamps_are_written_in_utc_like_go_and_rust(): void
    {
        $this->assertSame(
            '2026-12-04T10:30:00.123456Z',
            Field::formatDateTime(new \DateTimeImmutable('2026-12-04 07:30:00.123456', new \DateTimeZone('America/Sao_Paulo'))),
        );

        // Go's RFC3339Nano and Rust's jiff drop a zero fraction and trailing zeros.
        $this->assertSame('2027-01-01T00:00:00Z', Field::formatDateTime(new \DateTimeImmutable('2027-01-01T00:00:00Z')));
        $this->assertSame('2027-01-01T00:00:00.5Z', Field::formatDateTime(new \DateTimeImmutable('2027-01-01T00:00:00.500Z')));
    }

    public function test_whole_floats_read_as_integers_but_fractions_do_not(): void
    {
        $this->assertSame(3, Field::int(3.0, 'n'));

        $this->expectException(InvalidPayloadException::class);
        Field::int(3.5, 'n');
    }

    public function test_required_fields_must_be_present_and_not_null(): void
    {
        $this->expectExceptionObject(InvalidPayloadException::missing('thing_id'));

        ProcessThing::fromPayload(['thing_id' => null, 'tags' => []]);
    }

    public function test_errors_name_the_offending_path(): void
    {
        try {
            ProcessThing::fromPayload(['thing_id' => 1, 'tags' => ['a', 2]]);
            $this->fail('Expected an exception.');
        } catch (InvalidPayloadException $e) {
            $this->assertSame('The job data field "tags[1]" must be a string, int given.', $e->getMessage());
        }
    }

    public function test_optional_fields_accept_absent_and_null(): void
    {
        $this->assertNull(ProcessThing::fromPayload(['thing_id' => 1, 'tags' => []])->at);
        $this->assertNull(ProcessThing::fromPayload(['thing_id' => 1, 'tags' => [], 'at' => null])->at);
    }
}

enum IntCode: int
{
    case One = 1;
}

enum StringCode: string
{
    case One = '1';
}
