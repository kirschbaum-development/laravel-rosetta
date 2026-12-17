## Rosetta

Rosetta (`kirschbaum-development/laravel-rosetta`) lets this Laravel PHP app dispatch jobs to Laravel Rust or Laravel Go workers through Redis, a shared database queue or Amazon SQS. A job class that `implements PortableJob` and uses the `Portable` trait is dispatched as usual. For hand-written jobs, set `public string $queue = 'go';` and use `->onQueue('rust')` to override it for one dispatch.

- **Moving or setting up a job:** for moving a job to Go or Rust, setting Rosetta up, or creating a Go or Rust app to run jobs, use the `rosetta-development` skill. Its steps include `php artisan rosetta:port`.
- **Testing dispatches:** use `Rosetta::fake()`, then `Rosetta::assertDispatched()`, `assertDispatchedOn('go', Job::class)` or `assertDispatchedWithPayload(Job::class, [...])`. `Queue::fake()` doesn't see portable jobs.
- **Testing a port:** `Rosetta\Testing\ForeignWorker` runs a job in the real Go or Rust worker from a PHP test, and `PhpWorker` runs the PHP `handle()`. Parity tests live in `tests/Parity` and run with `vendor/bin/phpunit -c phpunit.parity.xml`, not in the default suite.
- **A portable job's `handle()`** is the PHP reference during a migration: don't delete it unless the user asks.
