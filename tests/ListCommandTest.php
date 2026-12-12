<?php

namespace Rosetta\Tests;

use Illuminate\Support\Facades\Artisan;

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
        $this->assertStringContainsString('score-contact', $output);
        $this->assertStringContainsString('workers.ping', $output);
    }

    public function test_it_says_how_to_start_when_there_are_none(): void
    {
        $this->app->useAppPath(__DIR__.'/Fixtures/Handlers');

        $this->artisan('rosetta:list')
            ->expectsOutputToContain('No portable jobs yet.')
            ->assertSuccessful();
    }
}
