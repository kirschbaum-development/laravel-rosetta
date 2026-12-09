## Rosetta

Rosetta (`rosetta/laravel`) lets this Laravel PHP app dispatch queue jobs that a Laravel Go or Laravel Rust app runs, on the Redis queue they share. A job class that `implements PortableJob` and uses the `Portable` trait is dispatched as usual, and runs wherever its `QUEUE` constant sends it.

- **Moving or setting up a job:** for moving a job to Go or Rust, setting Rosetta up, or creating a Go or Rust app to run jobs, use the `rosetta-development` skill. Its steps include `php artisan rosetta:port`.
- **Testing:** use `Rosetta::fake()` and `Rosetta::assertDispatched(Job::class)`, because `Queue::fake()` doesn't see portable jobs.
