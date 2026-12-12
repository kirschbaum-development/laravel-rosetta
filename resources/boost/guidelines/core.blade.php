## Rosetta

Rosetta (`rosetta/laravel`) lets this Laravel PHP app dispatch queue jobs that a Laravel Go or Laravel Rust app runs, on the Redis queue they share. A job class that `implements PortableJob` and uses the `Portable` trait is dispatched as usual, and runs wherever its `QUEUE` constant sends it.

- **Moving or setting up a job:** for moving a job to Go or Rust, setting Rosetta up, or creating a Go or Rust app to run jobs, use the `rosetta-development` skill. Its steps include `php artisan rosetta:port`.
- **Testing dispatches:** use `Rosetta::fake()`, then `Rosetta::assertDispatched()`, `assertDispatchedOn('go', Job::class)` or `assertDispatchedWithPayload(Job::class, [...])`. `Queue::fake()` doesn't see portable jobs.
- **Testing a port:** `Rosetta\Testing\ForeignWorker` runs a job in the real Go or Rust worker from a PHP test, and `PhpWorker` runs the PHP `handle()`. Parity tests live in `tests/Parity` and run with `vendor/bin/phpunit -c phpunit.parity.xml`, not in the default suite.
- **A portable job's `handle()`** is the PHP reference during a migration: don't delete it unless the user asks.
