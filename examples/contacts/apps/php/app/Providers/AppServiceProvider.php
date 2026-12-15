<?php

namespace App\Providers;

use App\Jobs\FindDuplicateContacts;
use Illuminate\Support\ServiceProvider;
use Rosetta\Facades\Rosetta;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Rosetta::handleHere(FindDuplicateContacts::class);
    }
}
