---
name: rosetta-development
description: Move Laravel PHP queue jobs to a Laravel Go or Laravel Rust app with Rosetta (rosetta/laravel), on the queue the apps already share. Use when the user wants to set up Rosetta, run a PHP job in Go or Rust, make a job portable, port a job's logic, create a Go or Rust app to run jobs, or work with PortableJob, the Portable trait, rosetta:port, rosetta:generate or Rosetta contracts.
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
| `php artisan rosetta:port {Job} {path-to-go-or-rust-app}` | Writes the job in the Go or Rust app (struct, name, retry policy, a handler that fails until ported), registers it there, and writes a prompt for porting the logic. Run by an agent, it ends by telling the agent to read that prompt. `--force` overwrites the job file. |
| `php artisan rosetta:list` | Lists the PHP app's portable jobs (classes under `app/` that implement `PortableJob`, and jobs generated from contracts), with each one's name, class and queue. |
| `php artisan rosetta:generate` | Generates every app's code from JSON contracts. Add `--check` in CI. Only for the contract workflow ([references/contracts.md](references/contracts.md)). |
| `php artisan rosetta:table` | Creates the shared `jobs` table, only when the apps share a database queue instead of Redis. |

## Set up Rosetta for a job

When the user asks to move a job, or to "set up Rosetta" for one, copy this checklist and work through it:

```
- [ ] 1. Check that the job can move
- [ ] 2. Record a baseline from the PHP job
- [ ] 3. Install rosetta/laravel in the PHP app
- [ ] 4. Find or create the Go or Rust app
- [ ] 5. Connect the two apps: Redis, the queue, databases
- [ ] 6. Make the PHP job portable
- [ ] 7. Run rosetta:port and port the logic
- [ ] 8. Run it end to end and compare with the baseline
- [ ] 9. Tell the user what changes in production
```

**Ask the user only what the code can't tell you:**
- which language, Go or Rust, if they didn't say
- which app should run the job, if there are several or none
- whether to create a new app
- whether it's safe to run the job for a baseline

### 1. Check that the job can move

Read the job's `handle()` and everything it calls. If the job doesn't fit, stop, and explain what would have to change first.

**Fit:**
- **Good fits:** work that's slow in PHP itself, such as calculations, parsing, matching and transforming data.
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

The port removes `handle()` from the PHP job, so first capture what the job does today:
- **Run it once:** on development data, through the PHP worker or `dispatch_sync`.
- **Note its effects:** rows written, files produced, counts, or a checksum you can compute.

You'll compare the Go or Rust run against this baseline.

**Ask first** if running the job has side effects outside the development environment, such as sending emails or charging customers.

### 3. Install rosetta/laravel

```bash
composer require rosetta/laravel
```

There's nothing to configure. Rosetta reuses the app's default Redis connection without its key prefix, because Go and Rust don't prefix queue keys. It defines a `rosetta` queue connection for portable jobs. Check that the install works with `php artisan list rosetta`: it should show the `rosetta:*` commands.

### 4. Find or create the Go or Rust app

**Find:** look in the repository and its sibling directories for:
- a `go.mod` that requires `go.laravel.com` (a Laravel Go app)
- a `Cargo.toml` that depends on `laravel-rust` (a Laravel Rust app)

**Create:** if there's none, or the user wants a new one, follow [references/go-app.md](references/go-app.md) or [references/rust-app.md](references/rust-app.md). The short version is `laravel new <name> --go` (or `--rust`). This needs the **Laravel CLI**: `laravel --version` must print `Laravel CLI`. Laravel Herd and the Composer installer also provide a `laravel` command, which can't create Go or Rust apps.

### 5. Connect the two apps

Each item below is required. Missing any one of them means jobs are dispatched and never run, with no error anywhere.

- **The same Redis server and database:**
  - The Go or Rust app reads `REDIS_URL` and `REDIS_DB`.
  - The PHP app reads `REDIS_URL`, or `REDIS_HOST`, `REDIS_PORT` and `REDIS_PASSWORD`, plus `REDIS_DB`.
  - A new app defaults to `REDIS_DB=0`.
- **Its own queue:** in the Go or Rust `.env`, set `QUEUE_CONNECTION=redis` (a new app defaults to `database`). Also set `REDIS_QUEUE=<queue>`, the queue the PHP job will name in step 6, such as `go`.
- **Only that queue:** one app per queue. Go and Rust fail jobs whose names they don't know, so never point their worker at a queue that PHP or another app also uses.
- **The databases the job uses:** add a connection to the PHP app's database, with the same name as in PHP, such as `crm`. The snippets are in the reference for each language. The PHP app keeps owning those tables, so don't add migrations for them.
- **Its own database, then migrated:** a new app's `DATABASE_URL` points at a PostgreSQL database named `laravel`, which may already belong to another project. Before you run `laravel migrate` or the app's tests, point `DATABASE_URL` at a database of its own; ask the user which one. Then run `laravel migrate`. That database holds the app's `failed_jobs` table, and its tests create `<database>_test_N` copies of it.

`rosetta:port` checks the queue name, `QUEUE_CONNECTION` and `REDIS_DB`, and warns when they don't match.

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
+    public const QUEUE = 'go';    // the Go or Rust app's REDIS_QUEUE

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
- **Leave the dispatch calls unchanged.** `->onQueue()`, `->delay()`, `->afterCommit()` and `->onConnection()` still work.
- **Update tests that fake the queue.** `Queue::fake()` doesn't see portable jobs, so tests that assert the job was dispatched need `Rosetta::fake()` and `Rosetta::assertDispatched(FindDuplicateContacts::class)`.

### 7. Run `rosetta:port` and port the logic

```bash
php artisan rosetta:port FindDuplicateContacts ../go
```

The command writes the job's file in the target app and registers the job there (in `jobs.All` for Go, in `src/jobs/mod.rs` and `src/lib.rs` for Rust). That file holds:
- the struct, with the name and JSON fields the PHP class uses
- the retry policy, from `$tries`, `$timeout`, `$backoff` and `$maxExceptions`
- a handler that fails with "not ported yet"

It also writes `storage/rosetta/port-{job}-{go|rust}.md` and ends with **"Next, for {agent}: read {file}…"**. Read that file and do what it says: it's the porting task, with the PHP code, the database schema and the rules. It's saved to a file because console output for agents can be reformatted or cut short.

**While porting:**
- **Keep the wire format.** Don't change the struct's fields, its `json` tags, the job's name or its retry options. They're the contract with PHP.
- **Port faithfully,** step by step. Keep the same algorithm and don't add concurrency, so that the results can be compared with the baseline.
- **Don't run `rosetta:port --force` after porting.** It would overwrite the ported file.

### 8. Run it end to end

1. **Build and test the target app:**
   - Go: `go vet ./...`, `go build ./...`, `go test ./...`
   - Rust: `cargo clippy`, `cargo test`
2. **Start its worker:** `laravel queue:work redis` in the app's directory. `laravel dev` also starts a worker, on `QUEUE_CONNECTION`.
3. **Dispatch the job from PHP the usual way.** The worker logs `find-duplicate-contacts  1.2s`.
4. **Compare the result with the baseline from step 2.** Floats can differ in the 15th significant digit: PHP stores them with 14. The porting prompt explains how to match exactly, if the user needs that.
5. **If the job fails,** run `laravel queue:failed` in the target app to see why.

**When nothing happens,** look at the queue:
- `redis-cli -n <REDIS_DB> lrange 'queues:{<queue>}' 0 -1` lists the waiting jobs.
- `HGETALL 'queues:{<queue>}:payloads'` shows their payloads.

### 9. Tell the user what changes in production

- **Run a new worker.** Deploy the Go or Rust app's worker (`./app queue:work redis` for Go, or the release binary for Rust), and supervise it like any queue worker.
- **Deploy in order:** the Go or Rust worker first, then the PHP change. Jobs sent earlier wait in Redis until a worker reads their queue.
- **Configure production:** the same Redis server, `REDIS_DB` and database credentials in both apps.
- **Know where failures go:** retries and failed jobs now live in the Go or Rust app (`laravel queue:failed`, `queue:retry`), not in PHP or Horizon.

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

## Many shared jobs

For more than a few jobs, describe each one once as a JSON contract, and let `rosetta:generate` write the PHP class and the Go and Rust types, with a CI check. See [references/contracts.md](references/contracts.md).
