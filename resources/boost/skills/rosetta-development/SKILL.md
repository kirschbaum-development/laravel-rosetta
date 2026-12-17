---
name: rosetta-development
description: Move Laravel PHP queue jobs to a Laravel Go or Laravel Rust app with Rosetta (kirschbaum-development/laravel-rosetta), on the queue the apps already share. Use when the user wants to set up Rosetta, run a PHP job in Go or Rust, make a job portable, port a job's logic, create a Go or Rust app to run jobs, or work with PortableJob, the Portable trait, rosetta:port, rosetta:generate or Rosetta contracts.
---

# Rosetta

## How it works

Laravel Go and Laravel Rust store queued jobs in the same JSON format, and Rosetta teaches Laravel PHP that format. So a PHP app dispatches a job as usual, and the stock `queue:work` of a Go or Rust app runs it. Only the PHP app has Rosetta code.

A job crosses languages as two things: its **name** (such as `find-duplicate-contacts`) and its **data**, as JSON with snake_case keys (`{"run_id": 42}`). The PHP class and the Go or Rust job must agree on both. The `rosetta:port` command writes the Go or Rust side to match, so you don't have to.

The payload on the queue:

```json
{"version": 1, "id": "01a2…", "job": "find-duplicate-contacts", "data": {"run_id": 42}, "dispatched_at": 1796645100}
```

## Commands

| Command | What it does |
|---|---|
| `php artisan rosetta:port {Job} {path-to-go-or-rust-app}` | Writes the job in the Go or Rust app (struct, name, PHP's defaults, retry policy, a handler that fails until ported), registers it there, and writes a prompt for porting the logic. Run by an agent, it ends by telling the agent to read that prompt. `--parity-test` also writes a parity test skeleton and `phpunit.parity.xml`. `--force` overwrites the job file. |
| `php artisan rosetta:list` | Lists the PHP app's portable jobs (classes under `app/` that implement `PortableJob`, and jobs generated from contracts), with each one's name, class and queue. |
| `php artisan rosetta:generate` | Generates every app's code from JSON contracts. Add `--check` in CI. Only for the contract workflow ([references/contracts.md](references/contracts.md)). |
| `php artisan rosetta:table` | Creates the shared `jobs` table, only when the apps share a database queue instead of Redis. |

## Set up Rosetta for a job

When the user asks to move a job, or to "set up Rosetta" for one, copy this checklist and work through it:

```
- [ ] 1. Check that the job can move
- [ ] 2. Record a baseline from the PHP job
- [ ] 3. Install kirschbaum-development/laravel-rosetta in the PHP app
- [ ] 4. Find or create the Go or Rust app
- [ ] 5. Connect the apps through Redis, a shared database queue or Amazon SQS
- [ ] 6. Make the PHP job portable, and pin its payload
- [ ] 7. Run rosetta:port and port the logic
- [ ] 8. Check the port: its tests, a parity test or an end-to-end run
- [ ] 9. Tell the user what changes in production, and how to roll out
```

**Ask the user only what the code can't tell you:**
- which PHP queue job to port and which framework to use (Laravel Rust or Laravel Go), if they didn't say
- which app should run the job, if there are several or none
- whether to create a new app
- whether it's safe to run the job for a baseline

### 1. Check that the job can move

Read the job's `handle()` and everything it calls. If the job doesn't fit, stop, and explain what would have to change first.

**Fit:**
- **Good fits:** work that's slow in PHP itself, such as calculations, parsing, matching and transforming data. If the user wants a recommendation, start with one job where profiling shows CPU time dominates. Measure it on the same inputs before suggesting another port.
- **Poor fits:** jobs that spend their time waiting on I/O, and jobs built on PHP-only libraries. Moving them won't make them faster, or the library has no equivalent.

**Constructor:** each parameter becomes a JSON field, so it must have one of these types:
- `int`, `float`, `string`, `bool` or `array`
- a backed enum
- a `DateTimeInterface` class
- a class implementing `PortableData`, which can `use Portable` itself
- a nullable version of any of these

An Eloquent model can't cross: pass its ID, and let the Go or Rust code load the row. Change the constructor and every dispatch site accordingly.

**What `handle()` touches:** list every external thing it uses: database tables, cache, files, HTTP APIs, mail and events. The Go or Rust app must reach each of them.

**Not supported across languages:**
- chains and batches
- encrypted jobs
- Horizon, for these jobs

### 2. Record a baseline

Capture what the job does today, before anything changes:
- **Run it once:** on development data, through the PHP worker or `dispatch_sync`.
- **Note its effects:** rows written, files produced, counts, or a checksum you can compute.

You'll compare the Go or Rust run against this baseline. The PHP `handle()` stays in place during the migration, so a parity test (step 8) can also compare the two automatically.

**Ask first** if running the job has side effects outside the development environment, such as sending emails or charging customers.

### 3. Install kirschbaum-development/laravel-rosetta

If the package is already installed, use that version. Otherwise, run this in the Laravel PHP app:

```bash
composer require kirschbaum-development/laravel-rosetta
```

Check the install with `php artisan list rosetta`: it should show the `rosetta:*` commands. Leave PHP's regular `QUEUE_CONNECTION` in place for PHP-only jobs.

Check `composer show kirschbaum-development/laravel-rosetta`. On `v0.1.0`, use `public const QUEUE = 'go';` in step 6 or `->onQueue('go')` at dispatch. That release ignores `$queue` and `#[Queue]` and lacks SQS support. Ask before switching an app to `dev-main`.

### 4. Find or create the Go or Rust app

**Find:** look in the repository and its sibling directories for:
- a `go.mod` that requires `go.laravel.com` (a Laravel Go app)
- a `Cargo.toml` that depends on `laravel-rust` (a Laravel Rust app)

**Create:** if there's none, or the user wants a new one, follow [references/go-app.md](references/go-app.md) or [references/rust-app.md](references/rust-app.md). The short version is `laravel new <name> --go` (or `--rust`). This needs the **Laravel CLI**: `laravel --version` must print `Laravel CLI`. Laravel Herd and the Composer installer also provide a `laravel` command, which can't create Go or Rust apps.

### 5. Connect the two apps

Check the job's `CONNECTION` and PHP's `ROSETTA_CONNECTION`. Use the project's chosen queue backend. If it's unclear which to use, ask.

- **Redis** (Rosetta's default): the `rosetta` queue connection reuses PHP's default Redis connection without its key prefix. Match the Redis server and `REDIS_DB` in both apps. In the worker set `QUEUE_CONNECTION=redis`, `REDIS_URL` and `REDIS_QUEUE=<queue>`.
- **Shared database**: follow `docs/queues.md#database` in the package. In PHP set `ROSETTA_CONNECTION=rosetta-database`, `ROSETTA_DB_CONNECTION` and `ROSETTA_DB_TABLE`. Use a portable table, separate from Laravel PHP's native `jobs` table. In the worker set `QUEUE_CONNECTION=database`, `DB_QUEUE_CONNECTION`, `DB_QUEUE_TABLE` and `DB_QUEUE=<queue>`. Both apps must reach the same table.
- **Amazon SQS**: follow `docs/queues.md#amazon-sqs`. Install `aws/aws-sdk-php` in PHP and use `ROSETTA_CONNECTION=rosetta-sqs`. Set `QUEUE_CONNECTION=sqs` and `SQS_QUEUE=<queue>` in the worker. Enable the Rust `sqs` feature. Confirm the region, account prefix, suffix and physical queue match. The Laravel Cloud managed `cloud` driver isn't supported.

For all backends:

- **Only that queue:** one app per queue. Go and Rust fail jobs whose names they don't know, so never point their worker at a queue that PHP or another app also uses.
- **The databases the job uses:** add a connection to the PHP app's database, with the same name as in PHP, such as `crm`. The snippets are in the reference for each language. The PHP app keeps owning those tables, so don't add migrations for them.
- **Its own database, then migrated:** a new app's `DATABASE_URL` points at a PostgreSQL database named `laravel`, which may already belong to another project. Before you run `laravel migrate` or the app's tests, point `DATABASE_URL` at a database of its own; ask the user which one. Then run `laravel migrate`. That database holds the app's `failed_jobs` table, and its tests create `<database>_test_N` copies of it.

`rosetta:port` checks the worker's queue name and `QUEUE_CONNECTION`, plus `REDIS_DB` for Redis. Confirm the actual server and database table yourself.

### 6. Make the PHP job portable

```diff
-use Illuminate\Contracts\Queue\ShouldQueue;
-use Illuminate\Foundation\Queue\Queueable;
+use Rosetta\Concerns\Portable;
+use Rosetta\Contracts\PortableJob;

-class FindDuplicateContacts implements ShouldQueue
+class FindDuplicateContacts implements PortableJob
 {
-    use Queueable;
+    use Portable;
+
+    public string $queue = 'go';

     public $tries = 1;            // keep: rosetta:port copies the retry policy
     public $timeout = 600;

     public function __construct(public int $runId) {}
```

**What `Portable` derives:**
- **The job's name:** the class name in kebab case, such as `find-duplicate-contacts`. Add `public const NAME = 'contacts.find-duplicates';` if the class might be renamed, because Go and Rust match on the name.
- **The JSON data:** from the constructor's parameters and the properties of the same name.
- **`dispatch()`:** from Rosetta's `Dispatchable`, which `Portable` includes.

**Rules:**
- **Remove Laravel's queue traits.** Remove `Queueable` (or `Dispatchable`, `InteractsWithQueue` and `SerializesModels`). `Queueable` and `Portable` both define `dispatch()`, so keeping it is a fatal error.
- **Match the worker's queue.** Use `$queue` on Laravel 12 or 13. Laravel 13 also supports `#[Queue('go')]` on the class with `use Illuminate\Queue\Attributes\Queue;`. An existing `QUEUE` constant wins over both for backward compatibility. Keep generated contracts unchanged. Without a job default or dispatch override, the selected connection supplies the queue.
- **Check runtime routing.** Rosetta reads class defaults. Move constructor-based routing to `->onQueue($destination)` at dispatch time. A constructor parameter named `$queue` is payload data.
- **Leave the dispatch calls unchanged.** `->onQueue()`, `->delay()`, `->afterCommit()` and `->onConnection()` still work.
- **Keep `handle()` and `failed()`.** They're the reference the port is compared with, and a fallback during the rollout (step 9). The worker never runs them in PHP unless the app opts in with `Rosetta::handleHere()`.
- **Update tests that fake the queue.** `Queue::fake()` doesn't see portable jobs, so tests that assert the job was dispatched need `Rosetta::fake()`, then `Rosetta::assertDispatchedOn('go', FindDuplicateContacts::class)` and `Rosetta::assertDispatchedWithPayload(FindDuplicateContacts::class, ['run_id' => 42])`.
- **Pin the payload.** Add a test with `Rosetta\Testing\PayloadFixtures::assertMatches(new FindDuplicateContacts(runId: 42), base_path('tests/rosetta/find-duplicate-contacts.json'))`. Its first run writes the fixture and fails: show the file to the user to review, then run it again. `rosetta:port` then asks for a test in the target app that reads the same file.

### 7. Run `rosetta:port` and port the logic

```bash
php artisan rosetta:port FindDuplicateContacts ../go --parity-test
```

Substitute the selected job and worker app path (`../rust` or `../go`, for example). The optional `--parity-test` helper uses disposable Redis even when production uses database queues or SQS. Use migrated test databases, including the worker's own database. Ask which test services to use if you can't tell. Without test Redis, omit the flag and compare the real worker against PHP on an isolated queue as described below.

The command writes the job's file in the target app and registers the job there (in `jobs.All` for Go, in `src/jobs/mod.rs` and `src/lib.rs` for Rust). That file holds:
- the struct, with the name and JSON fields the PHP class uses
- the PHP constructor's defaults, for payloads that leave an optional field out
- the retry policy, from `$tries`, `$timeout`, `$backoff` and `$maxExceptions`
- a handler that fails with "not ported yet"

It also writes `storage/rosetta/port-{job}-{go|rust}.md` and ends with **"Next, for {agent}: read {file}…"**. Read that file and do what it says: it's the porting task, with the PHP code, the database schema and the rules. It's saved to a file because console output for agents can be reformatted or cut short.

**While porting:**
- **Keep the wire format.** Don't change the struct's fields, its `json` tags, the job's name or its retry options. They're the contract with PHP.
- **Port faithfully,** step by step. Keep the same algorithm and don't add concurrency, so that the results can be compared with the baseline.
- **Don't run `rosetta:port --force` after porting.** It would overwrite the ported file.
- **Keep the PHP `handle()`.** The prompt asks for this too.

### 8. Check the port

1. **Build and test the target app:**
   - Go: `go vet ./...`, `go build ./...`, `go test ./...`
   - Rust: `cargo clippy`, `cargo test`

   The port's own tests must take their expected values from running the PHP code (for example in `php artisan tinker`), not from reasoning about it.
2. **Run the parity test,** if you wrote one: complete its TODOs, then run `vendor/bin/phpunit -c phpunit.parity.xml` in the PHP app until it passes.
   - **Test data:** committed, in test databases, with one case whose right answer you know.
   - **Comparison:** what both versions wrote, ignoring only generated IDs and durations.
   - **A failure case** too.

    Fix differences in the Go or Rust code; never hide them by ignoring a column. Compare `Rosetta\Testing\PhpWorker::run($job)` with `Rosetta\Testing\ForeignWorker::rust($path)` or `::go($path)`. The real worker starts in an empty directory by default. Pass its test `DATABASE_URL` and any other database URLs through `->environment([...])`; it won't read the worker app's `.env`. See `docs/testing.md` in the Rosetta package.
3. **Without a parity test, run it end to end by hand:**
   1. Start the target's worker on the isolated test queue: `laravel queue:work redis`, `laravel queue:work database` or `laravel queue:work sqs` in the app's directory.
   2. Dispatch the job from PHP the usual way. The worker logs `find-duplicate-contacts  1.2s`.
   3. Compare the result with the baseline from step 2.
4. **If the job fails,** run `laravel queue:failed` in the target app to see why.

**Common differences, which the prompt explains how to match:**
- **Floats:** PHP stores them in the database with 14 significant digits, so they can differ in the 15th.
- **Timestamps:** Laravel PHP writes them in whole seconds.

**When nothing happens,** check the queue name and shared table on database queues. For Redis, inspect the configured server:
- `redis-cli -n <REDIS_DB> lrange 'queues:{<queue>}' 0 -1` lists the waiting jobs.
- `HGETALL 'queues:{<queue>}:payloads'` shows their payloads.

### 9. Tell the user what changes in production

- **Run a new worker.** Use the worker binary with `queue:work redis`, `queue:work database` or `queue:work sqs` and supervise it like any queue worker.
- **Deploy in order:** the Go or Rust worker first, then the PHP change. Drain existing serialized PHP jobs with a compatible PHP worker.
- **Configure production:** confirm both apps use the same Redis server and `REDIS_DB`, portable database table or SQS queue.
- **Know where failures go:** retries and failed jobs now live in the Go or Rust app (`laravel queue:failed`, `queue:retry`), not in PHP or Horizon.
- **Roll out gradually, for a job that matters:**
  1. Register `Rosetta::handleHere(FindDuplicateContacts::class)` in a service provider. Check the PHP retry policy with `php artisan rosetta:list`.
  2. Set `ROSETTA_RETRY_AFTER` several seconds above the longest PHP job or worker timeout (for a 600-second timeout, use 630). PHP doesn't automatically renew its reservation. For a custom connection, set its `retry_after` instead. Make repeated attempts safe.
   3. Run `php artisan queue:work rosetta --queue=php` (use `rosetta-database` for a shared table or `rosetta-sqs` for SQS). Route each dispatch with `->onQueue(...)`: the target worker's queue for a small share, by feature flag or percentage, and `'php'` for the rest.
  4. Watch failures, queue age and results, then grow the share.

   To roll back, route new dispatches to `'php'`. Account for pending jobs and retries on the other queue separately. Never re-run a job in PHP automatically because the worker failed: it may have written part of its results.
- **Retire the PHP version** once the rollback window closes: delete `handle()`, `failed()` and the parity tests. Keep the payload fixture and the port's tests.

## Troubleshooting

| Symptom | Cause |
|---|---|
| The job never runs and stays in Redis | The target worker reads another queue (`REDIS_QUEUE`), uses another `QUEUE_CONNECTION`, or isn't running. |
| The job never runs and Redis looks empty | The apps use different Redis servers or databases (`REDIS_URL`, `REDIS_DB`). |
| The Go or Rust worker fails the job as unknown | `JobName()` or `#[job(name)]` doesn't match the PHP name, or the job isn't registered (`jobs.All`, `src/jobs/mod.rs`, `pub mod jobs;`). |
| The worker fails to decode the job | A struct field or `json` tag doesn't match the PHP constructor's snake_case keys. |
| The job times out after 60 seconds | Go and Rust read the timeout from `JobOptions` or `#[job(timeout)]`, not from PHP. |
| PHP fatal error: `dispatch` collision | The class still uses Laravel's `Queueable` or `Dispatchable` next to `Portable`. |
| `LogicException`: the parameter can't cross languages | A constructor parameter has an unsupported type. See step 1. |
| A parity test says `unfinished` | The worker left the job on its queue: a retry waiting for its backoff, a job name the worker doesn't know, or a Redis setting overridden in `environment()`. The message includes the worker's output. |
| A parity test can't see its rows in the worker | The test wrote them inside a transaction (`RefreshDatabase`, `DatabaseTransactions`), or `environment()` points the worker at another database. `ForeignWorker` refuses an open transaction on the connections passed to `sharing()`. |
| A parity test fails on `started_at` or a float column | Fractional seconds, or a float stored with more than 14 digits. Match PHP in the port (the prompt explains how); don't ignore the column. |

## Many shared jobs

For more than a few jobs, describe each one once as a JSON contract, and let `rosetta:generate` write the PHP class and the Go and Rust types, with a CI check. See [references/contracts.md](references/contracts.md).
