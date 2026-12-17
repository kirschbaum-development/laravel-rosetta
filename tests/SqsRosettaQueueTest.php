<?php

namespace Rosetta\Tests;

use Aws\Command;
use Aws\MockHandler;
use Aws\Result;
use Aws\Sqs\Exception\SqsException;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Rosetta\JobDefinition;
use Rosetta\Payload;
use Rosetta\Queue\SqsRosettaQueue;
use Rosetta\Tests\Fixtures\Handlers\ProcessThingHandler;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;

final class SqsRosettaQueueTest extends TestCase
{
    private MockHandler $aws;

    private SqsRosettaQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->aws = new MockHandler;
        config([
            'rosetta.connection' => 'rosetta-sqs',
            'queue.connections.rosetta-sqs' => [
                'driver' => 'rosetta-sqs', 'queue' => 'php', 'region' => 'us-east-1',
                'prefix' => 'https://sqs.us-east-1.amazonaws.com/123456789012',
                'suffix' => '-test', 'key' => 'test', 'secret' => 'test', 'handler' => $this->aws,
                'retry_after' => 135, 'block_for' => 5,
            ],
        ]);
        $this->queue = Queue::connection('rosetta-sqs');
    }

    public function test_a_delayed_dispatch_uses_the_native_envelope_and_queue_suffix(): void
    {
        $this->travelTo('2026-12-04 10:00:00.000001');
        $this->aws->append(new Result);
        $id = ProcessThing::dispatch(42, [])->onQueue('go')->delay(1800)->send();
        $send = $this->aws->getLastCommand();
        $this->assertSame('SendMessage', $send->getName());
        $this->assertSame('https://sqs.us-east-1.amazonaws.com/123456789012/go-test', $send['QueueUrl']);
        $this->assertSame(900, $send['DelaySeconds']);
        $envelope = json_decode($send['MessageBody'], true);
        $this->assertSame(now()->timestamp + 1801, $envelope['available_at']);
        $this->assertSame($id, Payload::decode($envelope['payload'])->id);

        // The deadline survives intermediate, final and early redeliveries.
        foreach ([900 => 900, 1200 => 601, 1800 => 1] as $elapsed => $remaining) {
            $this->travelTo('2026-12-04 10:00:00.000001');
            $this->travel($elapsed)->seconds();
            $this->aws->append(
                $this->message($send['MessageBody']),
                function ($hop) use ($envelope, $remaining) {
                    $this->assertSame($remaining, $hop['DelaySeconds']);
                    $this->assertSame($envelope, json_decode($hop['MessageBody'], true));

                    return new Result;
                },
                function ($delete) {
                    $this->assertSame('DeleteMessage', $delete->getName());
                    $this->assertSame('receipt', $delete['ReceiptHandle']);

                    return new Result;
                },
                new Result,
            );
            $this->assertNull($this->queue->pop('go'));
        }

        $this->travel(1)->second();
        $this->aws->append($this->message($send['MessageBody']));
        $this->assertSame($id, $this->queue->pop('go')->uuid());
    }

    public function test_fifo_preserves_native_group_and_deduplication_metadata_and_rejects_delays(): void
    {
        $this->aws->append(new Result);
        $payload = new Payload('id', 'order', ['id' => 42], now()->timestamp, [
            'group' => 'account-1', 'deduplication_id' => 'order-42',
        ]);
        $this->queue->pushRaw($payload->encode(), 'orders.fifo');
        $send = $this->aws->getLastCommand();
        $this->assertStringEndsWith('/orders-test.fifo', $send['QueueUrl']);
        $this->assertSame('account-1', $send['MessageGroupId']);
        $this->assertSame('order-42', $send['MessageDeduplicationId']);
        $this->assertFalse(isset($send['DelaySeconds']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FIFO');
        $this->queue->later(1, 'order', [], 'orders.fifo');
    }

    public function test_a_worker_hydrates_the_portable_job_and_deletes_by_receipt_handle(): void
    {
        ProcessThingHandler::reset();
        $this->registry()->register(new JobDefinition(
            'things.process', ProcessThing::class, handledHere: true, handler: ProcessThingHandler::class, tries: 4,
        ));
        $payload = Payload::make('things.process', ['thing_id' => 42, 'tags' => []]);
        $this->aws->append($this->message(json_encode(['payload' => $payload->encode()])), new Result);
        $job = $this->queue->pop();
        $receive = $this->aws->getLastCommand();
        $this->assertSame(135, $receive['VisibilityTimeout']);
        $this->assertSame(5, $receive['WaitTimeSeconds']);
        $this->assertSame($payload->id, $job->getJobId());
        $job->fire();
        $this->assertSame(42, ProcessThingHandler::$handled[0]['job']->thingId);
        $this->assertSame(3, ProcessThingHandler::$handled[0]['attempt']);
        $this->assertSame('DeleteMessage', $this->aws->getLastCommand()->getName());
        $this->assertSame('receipt', $this->aws->getLastCommand()['ReceiptHandle']);
        $this->assertFalse($job->renew());
    }

    public function test_release_changes_visibility_in_place_and_lost_receipts_cannot_be_renewed(): void
    {
        $this->aws->append(
            $this->message($this->fixture('go-users.welcome')),
            new Result,
            $this->message($this->fixture('rust-podcasts.process')),
            new SqsException('Expired', new Command('ChangeMessageVisibility'), ['code' => 'ReceiptHandleIsInvalid']),
        );
        $job = $this->queue->pop();
        $this->assertSame('users.welcome', $job->getName());
        $job->release(12);
        $change = $this->aws->getLastCommand();
        $this->assertSame('ChangeMessageVisibility', $change->getName());
        $this->assertSame(12, $change['VisibilityTimeout']);
        $this->assertSame('receipt', $change['ReceiptHandle']);
        $this->assertFalse($this->queue->pop()->renew());
    }

    public function test_the_size_limit_applies_to_the_encoded_envelope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('1 MiB');
        $this->queue->push('large', ['value' => str_repeat('"', 300000)]);
    }

    public function test_renewal_does_not_release_a_job_at_the_sqs_visibility_limit(): void
    {
        $this->aws->append($this->message($this->fixture('go-users.welcome')));
        $job = $this->queue->pop();
        $this->travel(12)->hours();
        $this->assertFalse($job->renew());
    }

    public function test_a_failed_delay_hop_leaves_the_original_message_for_redelivery(): void
    {
        $this->aws->append(
            $this->message(json_encode(['payload' => $this->fixture('go-users.welcome'), 'available_at' => now()->timestamp + 1200])),
            new SqsException('Denied', new Command('SendMessage'), ['code' => 'AccessDenied']),
        );
        $this->expectException(SqsException::class);
        $this->queue->pop();
    }

    private function message(string $body): Result
    {
        return new Result(['Messages' => [[
            'MessageId' => 'sqs-id', 'Body' => $body, 'ReceiptHandle' => 'receipt',
            'Attributes' => ['ApproximateReceiveCount' => '3'],
        ]]]);
    }
}
