<?php

namespace Rosetta\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Rosetta\Exceptions\InvalidPayloadException;
use Rosetta\Payload;

class PayloadTest extends TestCase
{
    public function test_it_writes_the_v1_wire_format(): void
    {
        $this->travelTo('2026-12-04 10:00:00');

        $payload = Payload::make('podcasts.process', ['podcast_id' => 42]);
        $decoded = json_decode($payload->encode(), true);

        $this->assertSame(['version', 'id', 'job', 'data', 'dispatched_at'], array_keys($decoded));
        $this->assertSame(1, $decoded['version']);
        $this->assertSame('podcasts.process', $decoded['job']);
        $this->assertSame(['podcast_id' => 42], $decoded['data']);
        $this->assertSame(1796378400, $decoded['dispatched_at']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $decoded['id'], 'ids are UUIDv7, like Go and Rust');
    }

    public function test_empty_data_is_a_json_object(): void
    {
        $this->assertStringContainsString('"data":{}', Payload::make('ping', [])->encode());
    }

    public function test_list_data_is_rejected(): void
    {
        $this->expectException(InvalidPayloadException::class);

        Payload::make('ping', [1, 2])->encode();
    }

    public static function invalidEnvelopeFields(): iterable
    {
        yield ['"data":false'];
        yield ['"data":[1]'];
        yield ['"data":{"items":[1e999]}'];
        yield ['"context":{"score":-1e999}'];
        yield ['"dispatched_at":9223372036854775808'];
        yield ['"dispatched_at":9.223372036854776e18'];
        yield ['"dispatched_at":1.5'];
        yield ['"dispatched_at":{}'];
        yield ['"dispatched_at":null'];
    }

    #[DataProvider('invalidEnvelopeFields')]
    public function test_invalid_wire_values_are_payload_errors(string $field): void
    {
        $this->expectException(InvalidPayloadException::class);

        Payload::decode('{"version":1,"id":"a","job":"x",'.$field.'}');
    }

    public function test_rust_unit_jobs_have_no_fields(): void
    {
        $payload = Payload::decode('{"version":1,"id":"a","job":"ping","data":null,"dispatched_at":1}');
        $this->assertSame([], $payload->dataArray());
        $this->assertEquals(new \stdClass, json_decode($payload->encode())->data);
    }

    public function test_empty_retry_data_is_restored_without_changing_nested_lists_or_objects(): void
    {
        $raw = '{"version":1,"id":"a","job":"x","data":[],"dispatched_at":1}';
        $this->assertSame(str_replace('[]', '{}', $raw), Payload::normalize($raw));

        $raw = str_replace('[]', '{"list":[],"object":{},"code":1.0}', $raw);
        $payload = Payload::decode($raw);
        $this->assertSame($raw, $payload->encode());
        $this->assertSame(1.0, $payload->dataArray()['code']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function framework_payloads(): array
    {
        $cases = [];

        foreach (glob(__DIR__.'/Fixtures/payloads/*.json') as $file) {
            $cases[basename($file, '.json')] = [basename($file, '.json')];
        }

        return $cases;
    }

    #[DataProvider('framework_payloads')]
    public function test_payloads_from_every_framework_round_trip_unchanged(string $fixture): void
    {
        $raw = $this->fixture($fixture);

        $this->assertSame(json_decode($raw, true), json_decode(Payload::decode($raw)->encode(), true));
    }

    public function test_unknown_keys_written_by_newer_frameworks_survive(): void
    {
        $raw = '{"version":1,"id":"a","job":"x","data":{},"dispatched_at":1,"context":{"tenant":"acme"},"chain":{"jobs":[]}}';

        $this->assertSame(json_decode($raw, true), json_decode(Payload::decode($raw)->encode(), true));
    }

    public function test_other_versions_are_refused(): void
    {
        $this->expectException(InvalidPayloadException::class);
        $this->expectExceptionMessage('payload format 2');

        Payload::decode('{"version":2,"id":"a","job":"x","data":{}}');
    }

    public function test_laravel_php_payloads_are_refused(): void
    {
        $this->expectException(InvalidPayloadException::class);

        Payload::decode('{"uuid":"a","displayName":"App\\\\Jobs\\\\X","job":"Illuminate\\\\Queue\\\\CallQueuedHandler@call","data":{"command":"O:8:..."}}');
    }

    public function test_laravel_keys_are_exposed_for_php_tooling_and_stripped_on_the_way_back(): void
    {
        $payload = Payload::make('x', ['a' => 1]);
        $forLaravel = json_decode($payload->encodeForLaravel(), true);

        $this->assertSame($payload->id, $forLaravel['uuid']);
        $this->assertSame('x', $forLaravel['displayName']);

        // queue:retry decodes payloads as arrays and re-encodes them, turning
        // empty objects into [], and adds `attempts`.
        $roundTripped = json_encode(['attempts' => 0, 'context' => []] + json_decode($payload->encodeForLaravel(), true));
        $normalized = json_decode(Payload::normalize($roundTripped), true);

        $this->assertSame(['version', 'id', 'job', 'data', 'dispatched_at'], array_keys($normalized));
    }
}
