<?php

namespace Rosetta\Tests;

use PHPUnit\Framework\TestCase;
use Rosetta\Exceptions\InvalidPayloadException;
use Rosetta\Support\Field;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;

class FieldTest extends TestCase
{
    public function test_go_and_rust_timestamps_are_read_to_the_microsecond(): void
    {
        foreach ([
            '2026-12-04T10:30:00.123456789Z',   // Go, nanoseconds
            '2026-12-04T10:30:00.123456Z',      // Rust (jiff)
            '2026-12-04T07:30:00.123456-03:00', // any offset
        ] as $value) {
            $this->assertSame('2026-12-04 10:30:00.123456', Field::dateTime($value, 'at')->format('Y-m-d H:i:s.u'), $value);
        }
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
