<?php

namespace Rosetta\Tests;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use LogicException;
use Rosetta\Exceptions\NotHandledHereException;
use Rosetta\Exceptions\UnknownJobException;
use Rosetta\Facades\Rosetta;
use Rosetta\JobDefinition;
use Rosetta\Jobs\RedisRosettaJob;
use Rosetta\Queue\RedisRosettaQueue;
use Rosetta\Tests\Fixtures\Handlers\ProcessThingHandler;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;
use Rosetta\Tests\Fixtures\Jobs\TallyWords;

/**
 * Runs against a real Redis (database 15): the layout must match Laravel Go
 * and Laravel Rust key for key.
 */
class RedisRosettaQueueTest extends TestCase
{
    use UsesTestRedis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTestRedis('things', 'words', 'elsewhere');
        ProcessThingHandler::reset();

        $this->registry()->register(new JobDefinition(
            'things.process', ProcessThing::class, consumer: 'php', queue: 'things',
            handledHere: true, handler: ProcessThingHandler::class, tries: 3, backoff: [5, 30], timeout: 20,
        ));
    }

    protected function queue(): RedisRosettaQueue
    {
        return Queue::connection('rosetta');
    }

    public function test_jobs_are_stored_with_the_go_and_rust_layout(): void
    {
        $id = ProcessThing::dispatch(thingId: 7, tags: ['a'])->send();
        $redis = Redis::connection('rosetta');

        $members = $redis->lrange('queues:{things}', 0, -1);
        $this->assertCount(1, $members);
        $this->assertNotSame($id, $members[0], 'the list holds an entry ID independent from the payload ID');

        $payload = json_decode($redis->hget('queues:{things}:payloads', $members[0]), true);
        $this->assertSame(['version' => 1, 'id' => $id, 'job' => 'things.process', 'data' => ['thing_id' => 7, 'tags' => ['a'], 'at' => null]], array_diff_key($payload, ['dispatched_at' => 1]));
        $this->assertSame(['1'], $redis->lrange('queues:{things}:notify', 0, -1));
        $this->assertSame([], $redis->keys('should-not-apply-*'));
    }

    public function test_the_contract_routes_jobs_to_the_consumer_queue_and_dispatch_can_override_it(): void
    {
        ProcessThing::dispatch(thingId: 1, tags: []);
        ProcessThing::dispatch(thingId: 2, tags: [])->onQueue('elsewhere');

        $this->assertSame(1, $this->queue()->size('things'));
        $this->assertSame(1, $this->queue()->size('elsewhere'));
    }

    public function test_delays_are_scored_in_milliseconds(): void
    {
        $this->travelTo('2026-12-04 10:00:00');

        ProcessThing::dispatch(thingId: 1, tags: [])->delay(30);

        $members = Redis::connection('rosetta')->zrange('queues:{things}:delayed', 0, -1, ['withscores' => true]);
        $this->assertSame([1796378430000.0], array_values($members));
        $this->assertSame(1, $this->queue()->delayedSize('things'));
        $this->assertNull($this->queue()->pop('things'));

        $this->travel(31)->seconds();
        $this->assertInstanceOf(RedisRosettaJob::class, $this->queue()->pop('things'));
    }

    public function test_fractional_milliseconds_never_make_a_job_available_early(): void
    {
        $this->travelTo('2026-12-04 10:00:00.000001');
        ProcessThing::dispatch(thingId: 1, tags: [])->delay(30);

        $this->travelTo('2026-12-04 10:00:30.000999');
        $this->assertNull($this->queue()->pop('things'));
        $this->travelTo('2026-12-04 10:00:30.001000');
        $this->assertInstanceOf(RedisRosettaJob::class, $this->queue()->pop('things'));
    }

    public function test_attempts_are_counted_by_the_backend_not_the_payload(): void
    {
        ProcessThing::dispatch(thingId: 1, tags: []);
        $raw = Redis::connection('rosetta')->hvals('queues:{things}:payloads')[0];

        $job = $this->queue()->pop('things');
        $this->assertSame(1, $job->attempts());
        $job->release(0);

        $job = $this->queue()->pop('things');
        $this->assertSame(2, $job->attempts());
        $this->assertSame($raw, $job->getStoredBody(), 'the payload is never rewritten');
    }

    public function test_a_worker_runs_the_handler_with_the_typed_job_and_deletes_it(): void
    {
        ProcessThing::dispatch(thingId: 9, tags: ['x'], at: new \DateTimeImmutable('2026-12-04T10:00:00Z'));

        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true]);

        $this->assertCount(1, ProcessThingHandler::$handled);
        $this->assertSame(9, ProcessThingHandler::$handled[0]['job']->thingId);
        $this->assertSame(0, $this->queue()->size('things'));
    }

    public function test_the_contract_retry_policy_applies(): void
    {
        $this->travelTo('2026-12-04 10:00:00');
        ProcessThingHandler::$throw = true;
        ProcessThing::dispatch(thingId: 1, tags: []);

        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true]);

        $this->assertSame(1, $this->queue()->delayedSize('things'), 'released with the first backoff');
        $score = Redis::connection('rosetta')->zrange('queues:{things}:delayed', 0, -1, ['withscores' => true]);
        $this->assertSame(1796378405000.0, array_values($score)[0]);
    }

    public function test_unknown_jobs_fail_permanently(): void
    {
        Event::fake([JobFailed::class]);
        $this->queue()->push('nobody.knows', ['a' => 1], 'things');

        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true, '--tries' => 5]);

        Event::assertDispatched(JobFailed::class, fn (JobFailed $event) => $event->exception instanceof UnknownJobException);
        $this->assertSame(0, $this->queue()->size('things'), 'not retried');
    }

    public function test_jobs_consumed_by_another_app_fail_permanently(): void
    {
        Event::fake([JobFailed::class]);
        $this->registry()->register(new JobDefinition('podcasts.process', consumer: 'go', queue: 'go'));
        $this->queue()->push('podcasts.process', ['podcast_id' => 1], 'things');

        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true]);

        Event::assertDispatched(JobFailed::class, fn (JobFailed $event) => $event->exception instanceof NotHandledHereException);
    }

    public function test_data_breaking_the_contract_fails_permanently_and_calls_failed_when_possible(): void
    {
        Event::fake([JobFailed::class]);
        $this->queue()->push('things.process', ['thing_id' => 'nope', 'tags' => []], 'things');

        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true]);

        Event::assertDispatched(JobFailed::class, fn (JobFailed $event) => str_contains($event->exception->getMessage(), '"thing_id" must be an integer'));
        $this->assertSame(0, $this->queue()->size('things'));
    }

    public function test_a_job_handled_here_runs_its_own_handle_and_failed(): void
    {
        TallyWords::reset();
        Rosetta::handleHere(TallyWords::class);

        TallyWords::dispatch('one two', 1.5);
        TallyWords::dispatch('');
        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'words', '--once' => true]);
        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'words', '--once' => true, '--tries' => 1]);

        $this->assertSame([['text' => 'one two', 'total' => 3.0, 'injected' => true]], TallyWords::$handled);
        $this->assertSame(['There is nothing to count.'], TallyWords::$failed);
        $this->assertSame(0, $this->queue()->size('words'));
    }

    public function test_handler_failed_hooks_receive_the_typed_job(): void
    {
        ProcessThingHandler::$throw = true;
        ProcessThing::dispatch(thingId: 5, tags: []);

        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true, '--tries' => 1]);
        $this->travel(10)->seconds();
        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true]);
        $this->travel(40)->seconds();
        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--once' => true]);

        $this->assertCount(1, ProcessThingHandler::$failed);
        $this->assertSame(5, ProcessThingHandler::$failed[0]['job']->thingId);
    }

    public function test_go_and_rust_payloads_are_processed(): void
    {
        $this->registry()->handle('users.welcome', ProcessThingHandlerForArrays::class);

        foreach (['go-users.welcome', 'rust-users.welcome'] as $fixture) {
            $this->queue()->pushRaw($this->fixture($fixture), 'things');
        }

        $this->artisan('queue:work', ['connection' => 'rosetta', '--queue' => 'things', '--stop-when-empty' => true]);

        $this->assertSame(['go', 'rust'], ProcessThingHandlerForArrays::$sources);
    }

    public function test_prefixed_redis_connections_are_refused(): void
    {
        $this->app['config']->set('queue.connections.prefixed', ['driver' => 'rosetta-redis', 'connection' => 'prefixed']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('key prefix "app-"');

        Queue::connection('prefixed')->push('x', []);
    }

    public function test_only_portable_jobs_can_be_pushed(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->queue()->push(new \stdClass);
    }

    public function test_the_fake_records_dispatches(): void
    {
        Rosetta::fake();

        ProcessThing::dispatch(thingId: 3, tags: []);
        Rosetta::dispatchNamed('podcasts.process', ['podcast_id' => 4]);

        Rosetta::assertDispatched(ProcessThing::class, fn (ProcessThing $job) => $job->thingId === 3);
        Rosetta::assertDispatched('podcasts.process', fn (array $data) => $data['podcast_id'] === 4);
        Rosetta::assertNotDispatched('invoices.generate');
        $this->assertSame(0, $this->queue()->size('things'));
    }
}

/**
 * A handler for a job with no generated class: it receives the raw data.
 */
class ProcessThingHandlerForArrays
{
    /** @var list<string> */
    public static array $sources = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data): void
    {
        static::$sources[] = $data['source'];
    }
}
