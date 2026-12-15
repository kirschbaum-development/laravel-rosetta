![Rosetta by Kirschbaum](screenshots/rosetta.png)

# Run a Laravel PHP job in Go or Rust

Keep your PHP dispatch call and your existing Redis or database queue. Rosetta writes the JSON jobs that Laravel Go and Laravel Rust already understand. Their stock workers run the jobs, and PHP can consume jobs sent the other way. Install Rosetta only in PHP.

## Onboard your agent

Paste this into your coding agent from your Laravel project. Replace `FindDuplicateContacts` with your job and `Go` with `Rust` if you prefer.

```text
Move my FindDuplicateContacts queue job to Laravel Go using Rosetta.
Keep dispatching from PHP and keep the PHP implementation for rollback.

Follow the setup checklist in this repository:
https://github.com/kirschbaum-development/laravel-rosetta/blob/main/resources/boost/skills/rosetta-development/SKILL.md

Inspect the job, record a PHP baseline on test data, then install Rosetta
and configure a dedicated queue. Ask before creating a new worker app.
Run the rosetta:port Artisan command with --parity-test for this job and
the worker app. Read the generated prompt and implement the handler.
Compare both workers on the same test data, including a failure case.
Show me the results, how to start the worker, and how to roll back.
```

Already using Laravel Boost? [Install the Rosetta skill](docs/migration.md#laravel-boost) once, then ask your agent to move a job by name. Prefer to do it yourself? [Start with the walkthrough](#move-your-first-job).

## One job, three workers

In the [contacts example](examples/contacts/README.md), a CRM checks 20,000 contacts for duplicates. It compares 17,312,117 pairs of names using Jaro–Winkler. Moving the matching step to Go or Rust cut it from **86 seconds to under 3 seconds**. All three workers wrote the same pairs and scores.

| Worker | Matching time | Duplicates found | Checksum |
| --- | ---: | ---: | ---: |
| PHP | 86.47 s | 181,231 | 892659851 |
| Go | 2.86 s | 181,231 | 892659851 |
| Rust | 2.92 s | 181,231 | 892659851 |

One run per worker on an Apple M2 Max (PHP 8.5.13, Go 1.27.0, Rust 1.100.1 release build). Timings exclude queue wait and database reads and writes. [Reproduce the benchmark](examples/contacts/README.md#benchmark) or [check parity](docs/testing.md#parity-tests) on your own data. Jobs that mostly wait for a database or API may see little improvement.

## Move your first job

You'll need PHP 8.3+, Laravel 12 or 13, Composer, Redis with PhpRedis, and a Laravel Go or Rust app. This walkthrough uses sibling directories `apps/php` and `apps/go`. [Set up a worker app](docs/migration.md#prepare-the-worker) or [use a database instead of Redis](docs/queues.md#database).

**1. Install in the PHP app.** To use the development branch from GitHub:

```bash
composer config repositories.rosetta vcs https://github.com/kirschbaum-development/laravel-rosetta
composer require rosetta/laravel:dev-main
```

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
+    public const QUEUE = 'go';

     public function __construct(public int $runId) {}
```

`Portable` supplies `dispatch()`, derives the name `find-duplicate-contacts` and turns `$runId` into `run_id`. [Check constructor types and retry settings](docs/migration.md#adapt-the-php-job) before switching traffic.

**3. Scaffold the worker and port the logic.** From `apps/php`:

```bash
php artisan rosetta:port FindDuplicateContacts ../go --parity-test
```

Check the registration result. The command writes a Go job with a **failing handler**, a parity test skeleton and a prompt with the PHP source and database schema. Implement the handler and complete the test yourself or [give the prompt to your coding agent](docs/migration.md#ai-agents). Configure test databases and a test Redis instance, then run `vendor/bin/phpunit -c phpunit.parity.xml`. The optional parity helper uses Redis even when production uses database queues.

**4. Start the consumer**, from `apps/go`:

```bash
laravel queue:work redis --queue=go
```

Now dispatch from PHP with a real run ID:

```php
use App\Jobs\FindDuplicateContacts;

FindDuplicateContacts::dispatch(runId: $run->id);
```

Check the worker output and the resulting rows. For Rust, substitute `../rust`, `QUEUE = 'rust'`, `REDIS_QUEUE=rust` and `--queue=rust`. For a gradual rollout, [keep a PHP fallback on a separate queue](docs/migration.md#rolling-out).

Run `php artisan rosetta:list` in PHP to check the queue, local handler and retry settings. It also flags PHP jobs whose configured timeouts can outlast their reservations.

## Guides

- [Queues and workers](docs/queues.md) — Redis, database migrations, routing, dispatching, PHP handlers and retries.
- [Migrating an existing job](docs/migration.md) — worker setup, `rosetta:port`, Laravel Boost, AI-assisted porting and rollback.
- [Contracts](docs/contracts.md) — generate PHP, Go, Rust and TypeScript types from JSON Schema and check them in CI.
- [Testing](docs/testing.md) — fake dispatches, share payload fixtures and compare real workers.

## Limitations

- Single jobs only. Keep chains, batches, closures, mailables and serialized PHP objects on native queues. Pass IDs instead of models.
- No payload encryption, Horizon support for portable queues, SQS or Laravel Cloud managed queue driver.
- PHP workers don't renew reservations. [Set `ROSETTA_RETRY_AFTER` above the effective timeout](docs/queues.md#timeouts-and-retries) to avoid a second worker starting the same job.
- The Go and Rust queue format is still evolving. [Check compatibility when upgrading](docs/queues.md#portable-format).

## Package tests

Run `composer install` and `composer test` with PDO SQLite. Redis tests are opt-in: install PhpRedis and run `ROSETTA_TEST_REDIS_PORT=6379 composer test` against an empty, disposable Redis instance. The host defaults to `127.0.0.1` and the database to `15`; override with `ROSETTA_TEST_REDIS_HOST` and `ROSETTA_TEST_REDIS_DB`.

The default suite uses a stand-in worker. The [interoperability workflow](.github/workflows/interop.yml) checks [both directions](tests/Interop/README.md) on Redis 7 and PostgreSQL 17 with Laravel Go and Laravel Rust 0.2.0, then compares the contacts workers' results.
