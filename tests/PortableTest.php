<?php

namespace Rosetta\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;
use LogicException;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableData;
use Rosetta\Exceptions\InvalidPayloadException;
use Rosetta\Tests\Fixtures\Data\Address;
use Rosetta\Tests\Fixtures\Data\Channel;
use Rosetta\Tests\Fixtures\Jobs\PingWorker;
use Rosetta\Tests\Fixtures\Jobs\SyncContact;

class PortableTest extends TestCase
{
    public function test_the_name_is_the_name_constant_or_the_class_name(): void
    {
        $this->assertSame('sync-contact', SyncContact::jobName());
        $this->assertSame('workers.ping', PingWorker::jobName());
    }

    public function test_the_payload_has_a_snake_case_key_per_constructor_parameter(): void
    {
        $job = new SyncContact(
            contactId: 7,
            channel: Channel::Phone,
            address: new Address('Porto Alegre'),
            since: CarbonImmutable::parse('2026-12-04 07:30:00.5', 'America/Sao_Paulo'),
            tags: ['vip'],
        );

        $this->assertSame([
            'contact_id' => 7,
            'channel' => 'phone',
            'address' => ['city' => 'Porto Alegre', 'postal_code' => null],
            'since' => '2026-12-04T10:30:00.5Z',
            'tags' => ['vip'],
            'score' => 0.5,
            'force' => false,
        ], $job->toPayload());

        $this->assertEquals($job, SyncContact::fromPayload(json_decode(json_encode($job->toPayload()), true)));
    }

    public function test_missing_optional_fields_take_their_defaults(): void
    {
        $job = SyncContact::fromPayload(['contact_id' => 1, 'channel' => 'email', 'address' => ['city' => 'Lisbon'], 'score' => 1]);

        $this->assertNull($job->since);
        $this->assertSame([], $job->tags);
        $this->assertSame(1.0, $job->score);
        $this->assertFalse($job->force);
        $this->assertNull($job->address->postalCode);
    }

    public function test_data_that_does_not_match_the_constructor_is_rejected(): void
    {
        $valid = ['contact_id' => 1, 'channel' => 'email', 'address' => ['city' => 'Lisbon']];

        foreach ([
            'The job data field "contact_id" is required.' => array_diff_key($valid, ['contact_id' => 1]),
            'The job data field "contact_id" must be an integer, string given.' => ['contact_id' => '1'] + $valid,
            'The job data field "address.city" is required.' => ['address' => ['postal_code' => '1100']] + $valid,
            'The job data field "channel" must be one of "email", "phone", "fax" given.' => ['channel' => 'fax'] + $valid,
            'The job data field "since" must be an RFC 3339 date-time string, string given.' => ['since' => 'yesterday'] + $valid,
        ] as $message => $data) {
            try {
                SyncContact::fromPayload($data);
                $this->fail("expected: {$message}");
            } catch (InvalidPayloadException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function test_types_without_a_json_shape_are_refused(): void
    {
        $job = new class(new \stdClass) implements PortableData
        {
            use Portable;

            public function __construct(public \stdClass $thing) {}
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('typed stdClass');
        $job->toPayload();
    }

    public function test_it_dispatches_to_the_queue_its_class_names(): void
    {
        try {
            Redis::connection('rosetta')->flushdb();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis is not available: '.$e->getMessage());
        }

        SyncContact::dispatch(contactId: 3, channel: Channel::Email, address: new Address('Lisbon', '1100'));

        $redis = Redis::connection('rosetta');
        $payload = json_decode((string) current($redis->hvals('queues:{go}:payloads')), true);
        $redis->flushdb();

        $this->assertSame('sync-contact', $payload['job']);
        $this->assertSame(['contact_id' => 3, 'channel' => 'email', 'address' => ['city' => 'Lisbon', 'postal_code' => '1100'], 'since' => null, 'tags' => [], 'score' => 0.5, 'force' => false], $payload['data']);
    }

    public function test_without_a_queue_constant_it_goes_to_the_connection_default_queue(): void
    {
        try {
            Redis::connection('rosetta')->flushdb();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis is not available: '.$e->getMessage());
        }

        PingWorker::dispatch();

        $redis = Redis::connection('rosetta');
        $keys = $redis->keys('queues:*');
        $redis->flushdb();

        // The test connection's default queue is "php"; in an app without one it's "default".
        $this->assertContains('queues:{php}', $keys);
    }
}
