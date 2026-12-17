<?php

namespace Rosetta\Tests;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Rosetta\Exceptions\InvalidPayloadException;
use Rosetta\JobDefinition;
use Rosetta\Payload;
use Rosetta\Queue\DatabaseRosettaQueue;
use Rosetta\Tests\Fixtures\Data\Channel;
use Rosetta\Tests\Fixtures\Handlers\ProcessThingHandler;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;
use Rosetta\Tests\Fixtures\Jobs\ScoreContact;

class DatabaseRosettaQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        ProcessThingHandler::reset();
        $this->registry()->register(new JobDefinition(
            'things.process', ProcessThing::class, consumer: 'php', queue: 'things',
            handledHere: true, handler: ProcessThingHandler::class, tries: 3, backoff: [5],
        ));

        // The migration `php artisan rosetta:table` publishes.
        $migration = str_replace(
            ['{{ table }}', '{{ connection }}'],
            ['jobs', "'testing'"],
            file_get_contents(__DIR__.'/../database/migrations/create_portable_jobs_table.php.stub'),
        );
        (eval('?>'.$migration))->up();
    }

    protected function queue(): DatabaseRosettaQueue
    {
        return Queue::connection('rosetta-database');
    }

    public function test_php_fallback_exposes_the_ported_jobs_retry_policy_to_laravel(): void
    {
        $this->registry()->handleHere(ScoreContact::class);
        ScoreContact::dispatch(contactId: 1, channel: Channel::Email)->onConnection('rosetta-database')->send();

        $job = $this->queue()->pop('go');
        $this->assertSame(3, $job->maxTries());
        $this->assertSame(120, $job->timeout());
        $this->assertSame('5,30', $job->backoff());
        $this->assertNull($job->maxExceptions());
    }

    public function test_rows_match_go_and_rust(): void
    {
        $this->travelTo('2026-12-04 10:00:00.123456');

        $id = ProcessThing::dispatch(thingId: 1, tags: [])->onConnection('rosetta-database')->delay(5)->send();
        $row = DB::table('jobs')->first();

        $this->assertSame('things', $row->queue);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertNull($row->reserved_at);
        $this->assertSame('2026-12-04 10:00:05.123456', $row->available_at, 'UTC timestamps with microseconds, not unix integers');
        $this->assertSame('2026-12-04 10:00:00.123456', $row->created_at);
        $this->assertSame($id, json_decode($row->payload, true)['id']);
    }

    public function test_claims_are_optimistic_and_count_attempts(): void
    {
        ProcessThing::dispatch(thingId: 1, tags: [])->onConnection('rosetta-database');

        $job = $this->queue()->pop('things');
        $this->assertSame(1, $job->attempts());
        $this->assertNull($this->queue()->pop('things'), 'a reserved job is not claimed twice');
        $this->assertSame(1, $this->queue()->reservedSize('things'));

        $job->release(0);
        $this->assertSame(1, DB::table('jobs')->count(), 'released in place, like Go and Rust');

        $job = $this->queue()->pop('things');
        $this->assertSame(2, $job->attempts());
        $job->delete();
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_lapsed_reservations_are_claimed_again(): void
    {
        ProcessThing::dispatch(thingId: 1, tags: [])->onConnection('rosetta-database');
        $stale = $this->queue()->pop('things');

        $this->travel(91)->seconds();
        $job = $this->queue()->pop('things');

        $this->assertSame(2, $job->attempts());
        $stale->delete();
        $this->assertSame(1, DB::table('jobs')->count(), 'the stale worker no longer owns the job');
    }

    public function test_native_unique_jobs_cannot_silently_run_without_lock_settlement(): void
    {
        Event::fake([JobFailed::class]);
        $payload = Payload::make('things.process', ['thing_id' => 42, 'tags' => []]);
        $raw = json_decode($payload->encode(), true);
        $raw['unique'] = ['id' => '42', 'owner' => 'native-worker', 'ttl' => 60000000000];
        $this->queue()->pushRaw(json_encode($raw), 'things');

        $this->queue()->pop('things')->fire();

        Event::assertDispatched(JobFailed::class, fn (JobFailed $event) => $event->exception instanceof InvalidPayloadException
            && str_contains($event->exception->getMessage(), 'unique job lock'));
        $this->assertSame([], ProcessThingHandler::$handled);
        $this->assertSame([], ProcessThingHandler::$failed);
    }

    public function test_a_worker_processes_go_and_rust_rows(): void
    {
        foreach (['go-users.welcome', 'rust-podcasts.process'] as $fixture) {
            $this->queue()->pushRaw($this->fixture($fixture), 'things');
        }
        $this->registry()->handle('users.welcome', Recorder::class);
        $this->registry()->handle('podcasts.process', Recorder::class);

        $this->artisan('queue:work', ['connection' => 'rosetta-database', '--queue' => 'things', '--stop-when-empty' => true]);

        $this->assertSame(['go users.welcome', 'rust podcasts.process'], Recorder::$seen);
        $this->assertSame(0, DB::table('jobs')->count());
    }
}

class Recorder
{
    /** @var list<string> */
    public static array $seen = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, Payload $payload): void
    {
        static::$seen[] = $data['source'].' '.$payload->job;
    }
}
