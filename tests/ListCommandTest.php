<?php

namespace Rosetta\Tests;

use Illuminate\Support\Facades\Artisan;
use Rosetta\JobDefinition;
use Rosetta\Tests\Fixtures\Handlers\ProcessThingHandler;

class ListCommandTest extends TestCase
{
    public function test_it_lists_the_jobs_made_portable_with_the_trait(): void
    {
        $this->app->useAppPath(__DIR__.'/Fixtures');

        $this->assertSame(0, Artisan::call('rosetta:list'));

        // Read the whole table: a job's name and class are on the same row.
        $output = Artisan::output();

        $this->assertStringContainsString('sync-contact', $output);
        $this->assertStringContainsString('Rosetta\Tests\Fixtures\Jobs\SyncContact', $output);
        $this->assertMatchesRegularExpression('/score-contact[^\n]*\|\s+go\s+\|/', $output);
        $this->assertStringContainsString('workers.ping', $output);
    }

    public function test_it_warns_without_failing_when_php_timeouts_reach_the_connection_reservation(): void
    {
        config(['queue.connections.rosetta-database.retry_after' => 45]);
        $this->registry()->register(new JobDefinition('equal', handledHere: true, handler: ProcessThingHandler::class, timeout: 90));
        $this->registry()->register(new JobDefinition('unlimited', handledHere: true, handler: ProcessThingHandler::class, timeout: 0));
        $this->registry()->register(new JobDefinition('long', connection: 'rosetta-database', handledHere: true, handler: ProcessThingHandler::class, timeout: 60));

        $this->artisan('rosetta:list')
            ->expectsOutputToContain('equal: timeout 90s, rosetta retry_after 90s')
            ->expectsOutputToContain('long: timeout 60s, rosetta-database retry_after 45s')
            ->expectsOutputToContain('unlimited: PHP timeout disabled, rosetta retry_after 90s')
            ->assertSuccessful();
    }

    public function test_it_skips_foreign_jobs_and_php_jobs_within_the_selected_reservation(): void
    {
        config(['rosetta.connection' => 'rosetta-database', 'queue.connections.rosetta-database.retry_after' => 180]);
        $this->registry()->register(new JobDefinition('foreign', timeout: 200));
        $this->registry()->register(new JobDefinition('local', handledHere: true, handler: ProcessThingHandler::class, timeout: 179));

        $this->artisan('rosetta:list')
            ->doesntExpectOutputToContain('retry_after')
            ->assertSuccessful();
    }

    public function test_it_says_how_to_start_when_there_are_none(): void
    {
        $this->app->useAppPath(__DIR__.'/Fixtures/Handlers');

        $this->artisan('rosetta:list')
            ->expectsOutputToContain('No portable jobs yet.')
            ->assertSuccessful();
    }
}
