<?php

namespace App\Providers;

use App\Crm\DemoDatabase;
use App\Jobs\FindDuplicateContacts;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Rosetta\Facades\Rosetta;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Rosetta::handleHere(FindDuplicateContacts::class);
        Event::listen(CommandStarting::class, DemoDatabase::beforeMigration(...));
    }
}
