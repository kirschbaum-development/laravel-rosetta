<?php

namespace Rosetta\Tests;

class ListCommandTest extends TestCase
{
    public function test_it_lists_the_jobs_made_portable_with_the_trait(): void
    {
        $this->app->useAppPath(__DIR__.'/Fixtures');

        $this->artisan('rosetta:list')
            ->expectsOutputToContain('sync-contact')
            ->expectsOutputToContain('Rosetta\Tests\Fixtures\Jobs\SyncContact')
            ->expectsOutputToContain('score-contact')
            ->expectsOutputToContain('workers.ping')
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
