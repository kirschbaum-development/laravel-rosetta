<?php

namespace Rosetta\Tests;

use PHPUnit\Framework\AssertionFailedError;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use Rosetta\Facades\Rosetta;
use Rosetta\Tests\Fixtures\Data\Address;
use Rosetta\Tests\Fixtures\Data\Channel;
use Rosetta\Tests\Fixtures\Jobs\PingWorker;
use Rosetta\Tests\Fixtures\Jobs\SyncContact;
use Rosetta\Tests\Fixtures\Jobs\TallyWords;

class FakeAssertionsTest extends TestCase
{
    public function test_it_records_the_queue_a_job_lands_on(): void
    {
        Rosetta::fake();

        SyncContact::dispatch(contactId: 1, channel: Channel::Email, address: new Address('Lisbon'));   // its QUEUE constant
        PingWorker::dispatch();                                                                       // no QUEUE: the connection's default
        TallyWords::dispatch('a b')->onQueue('elsewhere');                                             // the dispatch's choice

        Rosetta::assertDispatchedOn('go', SyncContact::class);
        Rosetta::assertDispatchedOn('php', PingWorker::class);
        Rosetta::assertDispatchedOn('elsewhere', TallyWords::class);
        Rosetta::assertDispatchedOn('go', SyncContact::class, fn (SyncContact $job) => $job->contactId === 1);

        $this->assertAssertionFails(
            fn () => Rosetta::assertDispatchedOn('rust', SyncContact::class),
            'The portable job [Rosetta\Tests\Fixtures\Jobs\SyncContact] was not dispatched to the [rust] queue. It was dispatched to: go.',
        );
    }

    public function test_it_asserts_the_data_sent_over_the_wire(): void
    {
        Rosetta::fake();

        SyncContact::dispatch(contactId: 3, channel: Channel::Phone, address: new Address('Lisbon', '1100'), tags: ['vip']);

        // Keys in any order; the encoded wire shape, not the PHP objects.
        Rosetta::assertDispatchedWithPayload(SyncContact::class, [
            'tags' => ['vip'],
            'channel' => 'phone',
            'contact_id' => 3,
            'address' => ['postal_code' => '1100', 'city' => 'Lisbon'],
            'since' => null,
            'score' => 0.5,
            'force' => false,
        ]);

        // By job name too.
        Rosetta::assertDispatchedWithPayload('sync-contact', [
            'contact_id' => 3, 'channel' => 'phone', 'address' => ['city' => 'Lisbon', 'postal_code' => '1100'],
            'since' => null, 'tags' => ['vip'], 'score' => 0.5, 'force' => false,
        ]);

        // JSON types are exact: 0.5 isn't "0.5", and a list keeps its order.
        $this->assertAssertionFails(fn () => Rosetta::assertDispatchedWithPayload(SyncContact::class, [
            'contact_id' => 3, 'channel' => 'phone', 'address' => ['city' => 'Lisbon', 'postal_code' => '1100'],
            'since' => null, 'tags' => ['vip'], 'score' => '0.5', 'force' => false,
        ]), "wasn't dispatched with this data");
    }

    public function test_it_compares_the_payload_encoded_at_dispatch(): void
    {
        Rosetta::fake();

        $job = new class(['a']) implements PortableJob
        {
            use Portable;

            public function __construct(public array $items) {}

            public static function jobName(): string
            {
                return 'items.mutable';
            }
        };

        Rosetta::dispatch($job)->send();
        $job->items[] = 'changed later';

        Rosetta::assertDispatchedWithPayload('items.mutable', ['items' => ['a']]);
        $this->assertSame(['a'], json_decode(Rosetta::payloads('items.mutable')[0])->data->items);
    }

    public function test_the_existing_assertions_still_work(): void
    {
        Rosetta::fake();

        TallyWords::dispatch('one two');

        Rosetta::assertDispatched(TallyWords::class, fn (TallyWords $job, array $dispatch) => $job->text === 'one two' && $dispatch['queue'] === 'words');
        Rosetta::assertDispatched(TallyWords::class, 1);
        Rosetta::assertNotDispatched(PingWorker::class);
    }

    private function assertAssertionFails(callable $assertion, string $message): void
    {
        try {
            $assertion();
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail('The assertion passed, but it should have failed.');
    }
}
