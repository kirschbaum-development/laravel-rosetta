# Rosetta

> One message, readable in every language.

Typed queue jobs that Laravel PHP, [Laravel Go](https://laravel.com/go), and [Laravel Rust](https://laravel.com/rust) can all dispatch and process. They share your existing Redis or database queues.

```php
// PHP dispatches; a Laravel Go worker runs it.
ProcessPodcast::dispatch(podcastId: 42, language: Language::PtBr, /* ... */);
```

```go
// Go dispatches; a Laravel PHP worker runs it.
queue.Dispatch(ctx, jobs.SendWelcomeEmail{UserID: 1001, /* ... */})
```

## How it works

Laravel Go and Laravel Rust already store jobs the same way. Their JSON payload, Redis layout and database `jobs` table match exactly. That shared format is called the **portable (v1) protocol** below:

```json
{"version":1,"id":"<uuidv7>","job":"podcasts.process","data":{"podcast_id":42},"dispatched_at":1796383526}
```

Laravel PHP stores jobs differently:
- `data.command` holds a `serialize()`d PHP object.
- Redis keys are prefixed and hold whole payloads.
- The `jobs` table uses integer timestamp columns.

This package teaches PHP the portable protocol. It doesn't change Go or Rust in any way.

| Piece | What it does |
| --- | --- |
| `rosetta-redis` queue driver | Stores jobs under `queues:{name}`, `:payloads`, `:attempts`, `:delayed`, `:reserved`, `:notify`. It runs the same Lua scripts as Laravel Go and uses no key prefix. |
| `rosetta-database` queue driver | Uses the Go/Rust `jobs` table: UTC `timestamp(6)` columns, optimistic claims guarded by `attempts`, and releases that update the row in place. |
| `RosettaJob` | Plugs portable payloads into `php artisan queue:work`. Retries, backoff, timeouts, events, `failed_jobs`, `queue:failed` and `queue:retry` all keep working. |
| `rosetta:generate` | Generates typed jobs for PHP, Go, Rust and TypeScript from JSON Schema contracts in your monorepo. |

Retry policy (tries, backoff, timeout) never travels in the payload. As in Go and Rust, **the consumer owns it**: it's declared once in the contract, and each consumer applies it.

## Installation

```bash
composer require rosetta/laravel
```

In a monorepo, before the package is published, require it from its folder:

```bash
composer config repositories.rosetta '{"type": "path", "url": "../../packages/rosetta"}'
composer require rosetta/laravel:@dev
```

**There is nothing to configure.** Rosetta defines what it needs, unless you define it yourself:

- **`database.redis.rosetta`:** your default Redis connection without its key prefix. Laravel Go and Rust never prefix queue keys, and the driver refuses a prefixed connection.
- **`queue.connections.rosetta`:** a portable queue on that connection. Dispatching needs nothing else, because each generated job class carries its queue. If this app also *consumes* portable jobs, its worker reads the queue named after the app in `rosetta.json`:

  ```bash
  php artisan queue:work rosetta
  ```

The only requirement is that every app uses the same Redis: the same `REDIS_URL` (or host and port) and `REDIS_DB`. All three frameworks read those same variable names. In the Go and Rust apps, set `REDIS_QUEUE` to the app's name in `rosetta.json` (for example `REDIS_QUEUE=go`), so their plain `queue:work redis` reads their own queue.

### Optional: a shared database instead of Redis

Name a database connection the Go and Rust apps also use, and create the shared table. Its columns match Laravel Go and Rust exactly:

```bash
# .env
ROSETTA_DB_CONNECTION=shared
```

```bash
php artisan rosetta:table --connection=shared
php artisan migrate
php artisan queue:work rosetta-database
```

## Start from an existing job

You don't need a contract or code generation to move one job. Implement `PortableJob` and use the `Portable` trait. It derives everything else from the class:

```php
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;

final class FindDuplicateContacts implements PortableJob
{
    use Portable;     // instead of Laravel's Queueable

    public function __construct(public int $runId, public float $threshold = 0.93) {}
}

FindDuplicateContacts::dispatch(runId: $run->id);
```

`Portable` includes Rosetta's `Dispatchable`, so remove Laravel's `Queueable` (or `Dispatchable`) trait: both define `dispatch()`.

That's enough when a single Go or Rust app runs your portable jobs: the job goes to the `default` queue, which Laravel Go and Laravel Rust workers read unless `REDIS_QUEUE` says otherwise. Two optional constants:

- **`NAME`:** the job's name, which Go and Rust match on. It defaults to the class name in kebab case (`find-duplicate-contacts`). Set it if the class might be renamed.
- **`QUEUE`:** the queue to send it to, such as `'go'`. Set it when more than one app consumes portable jobs from the same Redis, so each job reaches the right worker. `->onQueue()` on a single dispatch works too.

What the trait derives:

- **`jobName()`:** `NAME`, or the class name in kebab case.
- **`toPayload()`:** one snake_case key per constructor parameter, read from the property of the same name, so promoted properties work as they are: `{"run_id": 42, "threshold": 0.93}`.
- **`fromPayload()`:** the same keys, cast and checked by each parameter's type. Missing optional parameters take their defaults, and data of the wrong type fails the job without a retry.
- **Supported types:**
  - `int`, `float`, `string`, `bool` and `mixed`
  - `array`, passed through as JSON
  - backed enums, as their values
  - dates (`DateTimeInterface` classes), as RFC 3339 in UTC, the way Go and Rust write them
  - nested `PortableData` classes, which can `use Portable` too
  - nullable versions of all of these

  Any other type throws a `LogicException` that names the parameter.

The Go side is a plain Laravel Go job whose `JobName()` and `json` tags match. `JobOptions` is optional: add it for retries, or to set the queue Go itself dispatches to.

```go
type FindDuplicateContacts struct {
	RunID     int64   `json:"run_id"`
	Threshold float64 `json:"threshold"`
}

func (FindDuplicateContacts) JobName() string { return "find-duplicate-contacts" }
func (j FindDuplicateContacts) Handle(ctx context.Context) error { /* … */ }
```

Without a contract you keep the job name and the field names (and the queue, if you set one) in sync by hand. Once several jobs are shared between apps, contracts generate both sides from one file and let CI catch drift.

### Move the logic with `rosetta:port`

Once the PHP class is portable, `rosetta:port` starts the move to a Go or Rust app:

```bash
php artisan rosetta:port FindDuplicateContacts ../go     # or ../rust
```

It does three things:

1. **Writes the job's file in the target app:** the struct, with the job name and field names the PHP class uses, and a handler that fails with "not ported yet". That's the part that must match exactly, so it's derived from the PHP class rather than left to an agent. The command never overwrites an existing file without `--force`.
2. **Registers it:** in `jobs.All` (Go) or the `jobs` module (Rust).
3. **Writes a prompt for your coding agent** to port the logic, in `storage/rosetta/port-{job}-{go|rust}.md`. The prompt has:
   - the job's payload and queue, and whether the target's worker reads that queue
   - the PHP code the job uses: the job class and the app classes it references, followed a few levels deep
   - the database connection and the tables the code touches, with their columns read from the database
   - the target app's conventions: its `AGENTS.md`, and how to port `failed()`
   - rules for a faithful port: the same steps and algorithm, no added concurrency, and the PHP behaviors that differ in Go or Rust
   - instructions to remove `handle()` and `failed()` from the PHP job once the logic is ported

**Run by a coding agent,** the command tells the agent to read the prompt and carry on, so asking your agent to run `rosetta:port` is enough. It detects agents with [`laravel/agent-detector`](https://github.com/laravel/agent-detector), from the environment variables they set (`CLAUDECODE`, `AI_AGENT`, `CURSOR_AGENT`…). It points the agent at the file instead of printing the prompt, for two reasons:
- **The prompt contains code.** Console output for agents can be reformatted to save tokens (`laravel/pao` collapses whitespace).
- **Long output gets cut short.** Agents' shell tools truncate long output.

**Run from a normal terminal,** it prints the command to hand the prompt to your agent, from the repository's root:

```bash
claude "$(cat apps/php/storage/rosetta/port-find-duplicate-contacts-go.md)"
```

## AI agents: the Laravel Boost skill

Rosetta ships a [Laravel Boost](https://laravel.com/docs/boost) skill, `rosetta-development`, plus a short guideline that points agents to it. With them, a request like *"set up Rosetta for the FindDuplicateContacts job, to run in Go"* is enough. The agent follows a checklist:

1. **Checks that the job can move:** its constructor types, and what `handle()` touches.
2. **Records a baseline** from the PHP job.
3. **Installs Rosetta.**
4. **Finds the Go or Rust app, or creates one** with `laravel new --go` or `--rust`. The skill has the Laravel CLI's requirements, and the steps to configure a new app.
5. **Connects the apps:** Redis, the queue and the databases the job uses.
6. **Makes the PHP job portable.**
7. **Runs `rosetta:port` and ports the logic.**
8. **Runs the job end to end and compares it with the baseline.**
9. **Tells you what changes in production.**

To install them, run `php artisan boost:install` (or `boost:update`) and select `rosetta/laravel` in the list of third-party packages. Without prompts, add the package to `boost.json` first:

```json
{
    "packages": ["rosetta/laravel"]
}
```

The files are in `resources/boost/`.

## Contracts

A monorepo-level `rosetta.json` lists your apps:

```json
{
    "contracts": "contracts",
    "apps": {
        "php":  {"language": "php",  "path": "apps/php/app/Rosetta", "namespace": "App\\Rosetta"},
        "go":   {"language": "go",   "path": "apps/go/jobs", "package": "jobs"},
        "rust": {"language": "rust", "path": "apps/rust/src/jobs", "module": "crate::jobs"},
        "types": {"language": "typescript", "path": "contracts/generated/rosetta.ts"}
    }
}
```

Each job is one file in `contracts/jobs`. The file holds a stable name, the app that consumes the job (which is also the queue it goes to, unless you set `"queue"`), the consumer's retry policy, and a JSON Schema for the job's data:

```json
{
    "job": "podcasts.process",
    "class": "ProcessPodcast",
    "consumer": "go",
    "options": { "tries": 3, "backoff": [5, 30], "timeout": 120 },
    "data": {
        "type": "object",
        "required": ["podcast_id", "language"],
        "properties": {
            "podcast_id": { "type": "integer" },
            "language": { "$ref": "#/types/Language" },
            "requested_at": { "type": "string", "format": "date-time" }
        }
    }
}
```

Shared types (objects and string enums) live in `contracts/types/*.json` and are referenced as `#/types/Name`.

**Supported schema:**
- `object` with `properties` and `required`
- `string`, and string `enum`s
- `string` with `format: date-time` (RFC 3339, UTC)
- `integer` (int64)
- `number` (float64)
- `boolean`
- `array` with `items`
- `$ref`

Fields left out of `required` are optional. Field names must be snake_case.

**Not supported yet:** maps, unions (`oneOf`/`anyOf`) and recursive types. The generator rejects these with an explanation.

Then generate:

```bash
php artisan rosetta:generate          # or: vendor/bin/rosetta generate (no Laravel app needed)
php artisan rosetta:generate --check  # in CI: fails when generated code is stale
```

| Language | Generated | Yours (created once, never overwritten) |
| --- | --- | --- |
| PHP | `Jobs/*.php`: readonly and dispatchable, with `NAME` and `QUEUE` constants (plus `TRIES`, `BACKOFF`… for jobs this app consumes); `Types/*.php`; `Manifest.php` (app name + job → handler map), only if the app consumes jobs | `Handlers/{Job}Handler.php` for jobs this app consumes |
| Go | `rosetta.gen.go`: structs with `json` tags, `JobName()`, `JobOptions()`, contract-checking `UnmarshalJSON` | `{job}.go` with the `handle(ctx)` method |
| Rust | `rosetta.rs`: `#[derive(Queueable)]` + `#[job(name, queue, tries, …)]`; `handlers/mod.rs` | `handlers/{job}.rs` with `handle(job, attempt)`; `mod.rs` |
| TypeScript | Wire-shape interfaces and a `PortablePayload<Name>` type | |

Every language enforces the contract when it reads a job. A missing required field, a wrong type or an unknown enum value **fails the job permanently, without retries**. Unknown job names fail the same way.

## Dispatching

```php
use App\Rosetta\Jobs\ProcessPodcast;

ProcessPodcast::dispatch(podcastId: 42, language: Language::En)
    ->onConnection('rosetta-database')   // default: config('rosetta.connection')
    ->onQueue('urgent')               // default: the contract's queue
    ->delay(60)
    ->afterCommit();

$id = Rosetta::dispatch($job)->send();                            // push now, get the job's ID
Rosetta::dispatchNamed('podcasts.process', ['podcast_id' => 42]); // untyped
Queue::connection('rosetta')->push('podcasts.process', [...]);   // Laravel's API works too
```

Only portable jobs can go on a `rosetta-*` connection. Regular PHP jobs (`SerializesModels`, closures, mailables) stay on your regular connections.

## Handling

Run a worker on the app's queue as usual:

```bash
php artisan queue:work rosetta
```

The handler receives the typed job. It can also ask for the `RosettaJob` (attempts, release) or the raw `Payload`:

```php
class SendWelcomeEmailHandler
{
    public function handle(SendWelcomeEmail $job, RosettaJob $queueJob): void { /* ... */ }

    public function failed(SendWelcomeEmail $job, Throwable $exception): void { /* ... */ }
}
```

Jobs without a generated class can be handled from their raw data: `Rosetta::handle('reports.build', BuildReport::class)` with `handle(array $data)`. Handlers can also be overridden in `config/rosetta.php`.

## Testing

```php
Rosetta::fake();

// ...

Rosetta::assertDispatched(ProcessPodcast::class, fn (ProcessPodcast $job) => $job->podcastId === 42);
Rosetta::assertDispatched('podcasts.process');
Rosetta::assertNotDispatched(GenerateInvoice::class);
```

## Routing rules

- **Route every job to a queue only its consumer reads.** Laravel Go and Rust permanently fail any job name they don't know, so mixed queues lose jobs to the wrong worker. The contract's `queue` sets the default in every language.
- **A breaking change gets a new job name** (`podcasts.process.v2`). Adding an optional field is safe, because every language ignores fields it doesn't know.
- **Pass IDs, not models.** Go and Rust store a model as its bare primary key, so an `integer` ID is the portable equivalent.

## Limitations

- **Supported job shape.** Single jobs only. Chains and batches stay within one language: Go and Rust already encode chains differently.
- **Encryption.** There is no payload encryption.
- **Horizon.** Horizon doesn't read the portable Redis layout.
- **Laravel Cloud managed queues and SQS.** Not implemented yet. They use an SQS envelope (`{"payload": "..."}`) that both Go and Rust share, so they're a natural next driver.
- **Reservation renewal.** PHP workers don't heartbeat. A PHP job's reservation lasts `retry_after`, like Laravel's own drivers, while Go and Rust renew theirs every 15 seconds.
- **Unstable upstream format.** Laravel Go and Rust are 0.x. The `version` field makes a future format change fail loudly instead of being misread. The conformance fixtures in `tests/Fixtures/payloads` were captured from both frameworks; re-capture them when you upgrade.

## Tests

```bash
composer test   # needs Redis on 127.0.0.1 (database 15) for the Redis driver tests
```
