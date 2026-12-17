![Rosetta by Kirschbaum](screenshots/rosetta.png)

# Run a Laravel PHP job in Laravel Rust or Laravel Go

**Start with one CPU-heavy job.** If it spends most of its time comparing names, parsing data or doing calculations, try it in Laravel Rust or Laravel Go. Measure the gain on your own data. Jobs that mostly wait on an API or database query can stay in PHP.

Keep dispatching from PHP. Rosetta sends JSON jobs through [Redis](docs/queues.md#redis), a [shared database queue](docs/queues.md#database) or [Amazon SQS](docs/queues.md#amazon-sqs). The standard Laravel Rust and Laravel Go workers can run them, and PHP can consume jobs sent the other way. Install Rosetta only in PHP.

## Onboard your agent

Paste this into your coding agent from your Laravel PHP project. No edits needed. The [agent checklist](resources/boost/skills/rosetta-development/SKILL.md) covers installation, worker setup, porting, tests and rollback.

```text
Help me port an existing Laravel PHP queue job.
Ask which job and whether to use Laravel Rust or Laravel Go.
Follow the agent checklist linked in the README at
https://github.com/kirschbaum-development/laravel-rosetta
Install Rosetta in PHP, port the handler and test it
against the PHP version using isolated test data.
```

Already using Laravel Boost? [Install the Rosetta skill](docs/migration.md#laravel-boost) once, then ask your agent to move a job by name. Prefer to do it yourself? [Start with the walkthrough](#move-your-first-job).

## One job, three workers

In the [standalone Rosetta demo](https://github.com/kirschbaum-development/laravel-rosetta-demo), a CRM checks 20,000 contacts for duplicates. It compares 17,312,117 pairs of names using Jaro–Winkler. Moving the matching step to Go or Rust cut it from **86 seconds to under 3 seconds**. All three workers wrote the same pairs and scores.

| Worker | Matching time | Duplicates found | Checksum |
| --- | ---: | ---: | ---: |
| PHP | 86.47 s | 181,231 | 892659851 |
| Rust | 2.92 s | 181,231 | 892659851 |
| Go | 2.86 s | 181,231 | 892659851 |

One run per worker on an Apple M2 Max (PHP 8.5.13, Rust 1.100.1 release build, Go 1.27.0). Timings exclude queue wait and database reads and writes. [Reproduce the benchmark](https://github.com/kirschbaum-development/laravel-rosetta-demo#benchmark) or [check parity](docs/testing.md#parity-tests) on your own data.

## Move your first job

You'll need PHP 8.3+, Laravel 12 or 13, Composer and a [Laravel Rust or Laravel Go app](docs/migration.md#prepare-the-worker). This walkthrough uses Redis with PhpRedis and sibling directories `apps/php` and `apps/go`. For a [shared database](docs/queues.md#database) or [Amazon SQS](docs/queues.md#amazon-sqs), use the linked connection settings and worker commands instead.

**1. Install Rosetta with Composer.** From your Laravel PHP app, run:

```bash
composer require kirschbaum-development/laravel-rosetta
```

**Upgrading from 0.1.0?** Native queue defaults and Amazon SQS require Rosetta 0.2.0 or later. Existing `QUEUE` constants and `->onQueue()` overrides still work.

Point both apps at the same Redis server and `REDIS_DB`. Keep PHP's normal `QUEUE_CONNECTION` for PHP-only jobs. In the Go app set `QUEUE_CONNECTION=redis` and `REDIS_QUEUE=go`. Use a queue dedicated to this consumer: a worker can fail an unrecognized job rather than leave it for another worker.

**2. Make the existing PHP job portable.** In `app/Jobs/FindDuplicateContacts.php`, keep the constructor, `handle()` and `failed()`:

```diff
-use Illuminate\Contracts\Queue\ShouldQueue;
-use Illuminate\Foundation\Queue\Queueable;
+use Rosetta\Concerns\Portable;
+use Rosetta\Contracts\PortableJob;

-final class FindDuplicateContacts implements ShouldQueue
+final class FindDuplicateContacts implements PortableJob
 {
-    use Queueable;
+    use Portable;
+
+    public string $queue = 'go';

     public function __construct(public int $runId) {}
```

`$queue` sets the default queue on Laravel 12 and 13. On Laravel 13 you can also import `Illuminate\Queue\Attributes\Queue` and put `#[Queue('go')]` above the class. `->onQueue('rust')` [overrides the default](docs/queues.md#routing-and-dispatch) for one dispatch.

`Portable` supplies `dispatch()`, derives the name `find-duplicate-contacts` and turns `$runId` into `run_id`. [Check constructor types and retry settings](docs/migration.md#adapt-the-php-job) before switching traffic.

**3. Scaffold the worker and port the logic.** From `apps/php`:

```bash
php artisan rosetta:port FindDuplicateContacts ../go --parity-test
```

Check the registration result. The command writes a Go job with a **failing handler**, a parity test skeleton and a prompt with the PHP source and database schema. Implement the handler and complete the test yourself or [give the prompt to your coding agent](docs/migration.md#ai-agents). Configure test databases and a test Redis instance, then run `vendor/bin/phpunit -c phpunit.parity.xml`. The optional parity helper uses Redis even when production uses database queues or SQS.

**4. Start the consumer**, from `apps/go`:

```bash
laravel queue:work redis --queue=go
```

Now dispatch from PHP with a real run ID:

```php
use App\Jobs\FindDuplicateContacts;

FindDuplicateContacts::dispatch(runId: $run->id);
```

Check the worker output and the resulting rows. For Rust, substitute `../rust`, `$queue = 'rust'`, `REDIS_QUEUE=rust` and `--queue=rust`. For a gradual rollout, [keep a PHP fallback on a separate queue](docs/migration.md#rolling-out).

Run `php artisan rosetta:list` in PHP to check the queue, local handler and retry settings. It also flags PHP jobs whose configured timeouts can outlast their reservations.

## Guides

- [Queues and workers](docs/queues.md) — Redis, shared database tables, Amazon SQS, routing, PHP handlers and retries.
- [Migrating an existing job](docs/migration.md) — worker setup, `rosetta:port`, Laravel Boost, AI-assisted porting and rollback.
- [Contracts](docs/contracts.md) — generate PHP, Go, Rust and TypeScript types from JSON Schema and check them in CI.
- [Testing](docs/testing.md) — fake dispatches, share payload fixtures and compare real workers.

## Limitations

- Single jobs only. Keep [unique jobs](docs/queues.md#portable-format), chains, batches, closures, mailables and serialized PHP objects on native queues. Pass IDs instead of models.
- Rosetta needs a queue that separate apps can share. [Laravel Cloud managed queues](https://laravel.com/cloud/docs/queues) are provisioned per environment, so Rosetta doesn't support the `cloud` driver. On Laravel Cloud, use [workers](https://laravel.com/cloud/docs/workers) with shared Redis, a shared database or your own SQS queues.
- No payload encryption or Horizon support for portable queues.
- PHP workers don't renew reservations. [Set `ROSETTA_RETRY_AFTER` above the effective timeout](docs/queues.md#timeouts-and-retries) to avoid a second worker starting the same job.
- The Go and Rust queue format is still evolving. [Check compatibility when upgrading](docs/queues.md#portable-format).

## Package tests

Run `composer install` and `composer test` with PDO SQLite. Redis tests are opt-in: install PhpRedis and run `ROSETTA_TEST_REDIS_PORT=6379 composer test` against an empty, disposable Redis instance. The host defaults to `127.0.0.1` and the database to `15`; override with `ROSETTA_TEST_REDIS_HOST` and `ROSETTA_TEST_REDIS_DB`.

The default suite uses a stand-in worker. The [interoperability workflow](.github/workflows/interop.yml) tests **Laravel Rust and Laravel Go at 0.2.0, 0.3.0 and 0.4.0**. For each release it compiles generated handlers, [exchanges jobs in both directions](tests/Interop/README.md) on Redis 7, PostgreSQL 17 and emulated SQS (standard and FIFO), and compares both workers' results and failure handling with PHP.
