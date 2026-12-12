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

Until the package is on Packagist, require it from GitHub:

```bash
composer config repositories.rosetta vcs https://github.com/kirschbaum-development/laravel-rosetta
composer require rosetta/laravel:dev-main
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

1. **Writes the job's file in the target app.** That's the part that must match the PHP class exactly, so it's derived from the class rather than left to an agent:
   - the struct, with the job's name and the PHP constructor's field names
   - the PHP constructor's defaults, for payloads that leave an optional field out: an `UnmarshalJSON` in Go, `#[serde(default = …)]` functions in Rust
   - the retry policy, from the class's `$tries`, `$timeout`, `$backoff` and `$maxExceptions`. Go and Rust read it from the job, not the payload, and default to a 60-second timeout.
   - a handler that fails with "not ported yet"

   It never overwrites an existing file without `--force`.
2. **Registers it:** in `jobs.All` (Go), or the `jobs` module and `src/lib.rs` (Rust).
3. **Writes a prompt for your coding agent** to port the logic, in `storage/rosetta/port-{job}-{go|rust}.md`. The prompt has:
   - the job's payload and queue, and whether the target's worker reads that queue
   - the PHP code the job uses: the job class and the app classes it references, followed a few levels deep
   - the database connection and the tables the code touches, with their columns read from the database
   - the target app's conventions: its `AGENTS.md`, and how to port `failed()`
   - rules for a faithful port: the same steps and algorithm, no added concurrency, and the PHP behaviors that differ in Go or Rust (byte strings, integer division, whole-second timestamps, 14-digit floats in the database, and others)
   - a step to test the payload against the job's payload fixture, when `tests/rosetta/{job}.json` exists (see [Testing](#testing))
   - an instruction to **keep** the PHP `handle()` and `failed()`. They're the reference the port is compared with, and a fallback during the rollout. Remove them once the port is trusted.

**`--parity-test`** also writes `tests/Parity/{Job}ParityTest.php` and `phpunit.parity.xml`, and the prompt then ends with "make the parity test pass". The test is a skeleton that fails until its TODOs are filled in: the test data, the test databases, and the comparison. A completed test is never overwritten. See [Parity tests](#parity-tests).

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
7. **Runs `rosetta:port` and ports the logic,** keeping the PHP `handle()` as the reference. It uses `--parity-test` when the project can run parity tests.
8. **Checks the port:** the port's own tests, a payload fixture, and a parity test or an end-to-end run compared with the baseline.
9. **Tells you what changes in production,** and how to roll the job out gradually.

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

A portable job with its own `handle()`, such as a job made portable with the `Portable` trait, can run here too: `Rosetta::handleHere(FindDuplicateContacts::class)`, in a service provider. The worker then hydrates the job from its payload and calls its `handle()` and `failed()`, as Laravel does for an ordinary job. That's how a job moving to Go or Rust keeps a PHP fallback (see [Rolling out](#rolling-out)).

## Testing

Rosetta's testing helpers cover three levels, from fast and isolated to end to end:

| What you check | Helper | Needs |
|---|---|---|
| The app dispatches the job, to the right queue, with the right data | `Rosetta::fake()` | Nothing |
| PHP and the Go or Rust app agree on the payload | `PayloadFixtures` | Nothing (the Go or Rust test reads the same file) |
| The Go or Rust port does what the PHP job does | `ForeignWorker`, `PhpWorker` | Redis, the worker, test databases |

### Faking dispatches

```php
use Rosetta\Facades\Rosetta;

Rosetta::fake();

FindDuplicateContacts::dispatch(42);

Rosetta::assertDispatched(FindDuplicateContacts::class, fn (FindDuplicateContacts $job) => $job->runId === 42);
Rosetta::assertDispatchedOn('go', FindDuplicateContacts::class);
Rosetta::assertDispatchedWithPayload(FindDuplicateContacts::class, ['run_id' => 42]);
Rosetta::assertNotDispatched(GenerateInvoice::class);
```

- **`assertDispatchedOn()`** checks the queue the job would land on: the dispatch's `onQueue()`, then the job's `QUEUE`, then the connection's default queue.
- **`assertDispatchedWithPayload()`** checks the JSON data exactly as it goes over the wire, encoded when the job was dispatched: snake_case keys in any order, lists in order, and exact JSON types (`0.5` isn't `"0.5"`).
- **`Queue::fake()` doesn't see portable jobs.** They go through Rosetta, not Laravel's queue.

The fake records what the app asked to send. It doesn't prove the job was stored, delivered or run.

### Payload fixtures

A payload fixture is a reviewed JSON file that pins what PHP sends for a job, so that the Go or Rust app's tests can check that they read the same thing:

```php
use Rosetta\Testing\PayloadFixtures;

public function test_the_payload_matches_the_reviewed_fixture(): void
{
    PayloadFixtures::assertMatches(new FindDuplicateContacts(runId: 42), base_path('tests/rosetta/find-duplicate-contacts.json'));
}
```

```json
{"version": 1, "job": "find-duplicate-contacts", "data": {"run_id": 42}}
```

- **The first run writes the file and fails,** so a person reviews and commits it. After that, the test fails whenever the payload changes.
- **It never rewrites an existing fixture.** To change the payload on purpose, keep the old fixture under another name while jobs in the old shape can still be queued, delete this one, and run the test again.
- **Older payloads:** `PayloadFixtures::data($path)` reads a fixture's data, so a test can check that PHP still reads payloads in an older shape: `FindDuplicateContacts::fromPayload(PayloadFixtures::data(...))`.
- **Use values that would show a mistake:** non-zero numbers and non-empty strings, so a renamed field doesn't pass as a zero value.

The Go app's test reads the same file, here from a monorepo with the apps in `apps/php` and `apps/go`. It decodes it the way Laravel Go does (`encoding/json/v2`), so a renamed field or a changed type fails it:

```go
func TestItReadsThePHPPayload(t *testing.T) {
	file, _ := os.ReadFile("../../php/tests/rosetta/find-duplicate-contacts.json")
	var fixture struct {
		Job  string         `json:"job"`
		Data map[string]any `json:"data"`
	}
	json.Unmarshal(file, &fixture)
	data, _ := json.Marshal(fixture.Data)

	var job FindDuplicateContacts
	if err := json.Unmarshal(data, &job); err != nil || job.RunID != 42 || fixture.Job != job.JobName() {
		t.Fatalf("the Go job doesn't read PHP's payload: %v %+v", err, job)
	}
}
```

**Rust:** Laravel Rust has no public way to decode a job outside its worker, so test Rust's side end to end, with a parity test. **Separate repositories:** publish the fixtures with the PHP app, such as in a release, rather than reading a sibling directory.

### Running the real Go or Rust worker

`ForeignWorker` runs a job in the real Laravel Go or Laravel Rust worker, from a PHP test:

```php
use Rosetta\Testing\ForeignWorker;

$run = ForeignWorker::go(base_path('../go'))              // or ForeignWorker::rust(base_path('../rust'))
    ->usingBinary(env('ROSETTA_WORKER_GO'))                 // a prebuilt worker, in CI; ignored when unset
    ->environment(['CRM_DATABASE_URL' => 'postgres://postgres@127.0.0.1/crm_test'])
    ->sharing('crm')
    ->run(new FindDuplicateContacts($runId));

$run->assertSucceeded();                                    // or ->assertFailed('contact 7 has an empty name')
```

**For each run, it:**
1. **Checks the run is safe:**
   - `APP_ENV` is `testing`
   - `Rosetta::fake()` isn't active
   - the queue connection uses `rosetta-redis`
   - none of the `sharing()` database connections has an open transaction, or is an in-memory SQLite database. The worker is another process, so it can't see rows a test hasn't committed.
2. **Dispatches the job** through the app's Rosetta connection, to a queue of its own.
3. **Runs the worker once on that queue:** `queue:work redis --queue=… --stop-when-empty`.
4. **Reads the outcome** from the worker's output (it exits 0 even when the job fails), counts what's left on the queue, and deletes the queue, even on a timeout.

**Building the worker:** `go()` builds the app with `go build` the first time a test needs it, about a second once Go's build cache is warm. `rust()` runs `cargo build --release`, which takes minutes when cold. `usingBinary()` skips the build, and `ForeignWorker::executable($path)` runs any prebuilt binary.

**The worker's environment:** the worker runs from an empty directory, so it reads **no `.env` file**. Its environment holds only:
- the system's variables (`PATH`, `HOME`, the Go and Cargo settings)
- the Redis settings the PHP app dispatched with (`REDIS_URL`, `REDIS_DB`), and `REDIS_QUEUE` set to the run's queue
- `APP_ENV=testing`, a random `APP_KEY`, `QUEUE_CONNECTION=redis` and `CACHE_STORE=memory`
- whatever you pass to `environment()`, which overrides the rest

Nothing else from the PHP process reaches it: PHP's `DB_CONNECTION=sqlite` would mean something else to the Go app. Use `inAppDirectory()` to run from the app's directory and read its `.env` instead.

**The result:** `JobRun` has these methods:
- `outcome()`: `succeeded`, `failed`, `retrying`, `released`, `deleted`, `unfinished` (jobs left on the queue) or `worker error` (a non-zero exit)
- `error()`, `attempts`, `output` and `id`
- `assertSucceeded()` and `assertFailed(?string $message)`

The assertions fail closed. Only a last attempt that succeeded, a clean exit and an empty queue pass `assertSucceeded()`. A retry still waiting for its backoff, a job the worker never took, or a crash passes neither assertion, and the message includes the worker's output.

**Its limits:**
- **One run.** It runs until the queue is empty, so a job with a backoff shows as `unfinished`. Retries and idempotency need their own tests.
- **Child jobs:** jobs the job dispatches with no queue land on the run's queue and run too. Jobs sent to other queues don't run.
- **Only the worker's environment is controlled.** A Go or Rust app's code can still fall back to a hardcoded URL for a variable you didn't set: pass every database and service the job uses, and use test credentials.

### Parity tests

A parity test runs the PHP implementation and the port on the same data, and compares what they did. It's the check that a port is faithful, and it's what found the bugs that matching counts and checksums missed, such as fractional-second timestamps and full-precision floats.

```php
public function test_go_finds_the_same_duplicates_as_php(): void
{
    [$php, $go] = [$this->newRun(), $this->newRun()];

    PhpWorker::run(new FindDuplicateContacts($php))->assertSucceeded();
    $this->worker()->run(new FindDuplicateContacts($go))->assertSucceeded();

    $this->assertSame($this->runRow($php), $this->runRow($go));
    $this->assertSame($this->pairs($php), $this->pairs($go));

    // One answer a person knows, so both can't pass by being equally wrong.
    $this->assertContains([9001, 9002], $this->pairIds($go));
}
```

**`PhpWorker::run($job)`** runs the PHP implementation the way a queue worker would:
- `handle()` is called through the container, so its dependencies are injected.
- `failed()` is called when it throws.
- A portable job first goes through its payload (`toPayload()`, JSON, `fromPayload()`), so the PHP side reads exactly what the worker receives.

It accepts any job with a `handle()`: the portable job itself, while it keeps its `handle()`, or the original `ShouldQueue` class, if you kept a copy.

**Writing a good parity test:**
- **Commit the data.** Use test databases, and don't use `RefreshDatabase` or `DatabaseTransactions` for the shared connections. Check that the connection really is a test database before seeding.
- **Give each run its own inputs,** such as a run ID. For jobs that update or delete existing rows, reset the data between the runs instead, and include a row that must stay untouched.
- **Compare the effects that matter,** with exact types. Read floats as the database stores them (`score::text` in PostgreSQL), and timestamps by their precision and range. Ignore only values that differ between runs, such as generated IDs and durations, never whole columns by habit.
- **Assert one known answer,** from a tiny hand-checked dataset.
- **Test a failure too,** and compare both runs' partial writes.
- **Side effects outside the database** aren't compared. Mail, HTTP calls, files and events need a sink both apps can write to, such as a mail catcher or an HTTP recorder. A PHP fake can't see the worker's side.

**Keep parity tests out of the default suite.** They need the worker, Redis and test databases, so run them with their own configuration, `vendor/bin/phpunit -c phpunit.parity.xml`. `rosetta:port --parity-test` writes that file from your `phpunit.xml`, with only `tests/Parity`.

**After the migration:** parity tests are useful while the PHP version is a trustworthy reference. When the rollout is done, delete the PHP `handle()` and the parity tests. Keep the payload fixtures, the port's own tests, and a small end-to-end test with `ForeignWorker`.

### In CI

Build each worker once, in the job that already tests that app, and pass the binary to the PHP parity job. The PHP job then needs no Go or Rust toolchain. For a monorepo with the apps in `apps/php` and `apps/go`, in GitHub Actions:

```yaml
  go:
    steps:
      - uses: actions/setup-go@v5
        with: { go-version-file: apps/go/go.mod }
      - run: go test ./... && go build -o worker-go .
        working-directory: apps/go
      - uses: actions/upload-artifact@v4
        with: { name: worker-go, path: apps/go/worker-go }

  parity:
    needs: [go]
    services: { postgres: …, redis: … }
    env:
      ROSETTA_WORKER_GO: ${{ github.workspace }}/workers/worker-go
    steps:
      - uses: actions/download-artifact@v4
        with: { name: worker-go, path: workers }
      - run: chmod +x "$ROSETTA_WORKER_GO"
      # create and migrate the test databases, then:
      - run: vendor/bin/phpunit -c phpunit.parity.xml
        working-directory: apps/php
```

- **Run parity where production runs.** Go may fuse a multiply and an add into one instruction on arm64, which rounds differently from PHP. If production runs on arm64, run the parity job on an arm64 runner too (such as `ubuntu-24.04-arm`), and test values near your thresholds.
- **Use disposable services.** The parity job's Postgres and Redis should hold nothing else, and its credentials should reach nothing else.

## Rolling out

Tests show that a port is faithful on test data. For a job that matters, roll it out gradually:

1. **Deploy the Go or Rust worker first,** then the PHP change. Jobs dispatched before the worker runs wait in Redis.
2. **Keep the PHP version runnable.** With the job's `handle()` still in place, `Rosetta::handleHere(FindDuplicateContacts::class)` (in a service provider) lets PHP's own worker run it from its own queue:

   ```php
   FindDuplicateContacts::dispatch($runId)->onQueue(
       Feature::active('dedupe-in-go') ? 'go' : 'php',   // a feature flag, a percentage, a tenant list…
   );
   ```

   ```bash
   php artisan queue:work rosetta --queue=php
   ```

3. **Send a small share of new dispatches to the port,** and watch its failure rate, its queue's age, its duration, and the results.
4. **Switch new dispatches back if anything looks wrong.** Never re-run a job in PHP automatically because the worker failed or timed out: it may have written part of its results. Decide case by case.
5. **Retire the PHP version** when the rollback window closes: delete `handle()`, `failed()` and the parity tests.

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
composer install
composer test   # needs Redis on 127.0.0.1 (database 15) for the Redis driver tests
```

`ForeignWorkerTest` runs a stand-in worker (`tests/Fixtures/bin/fake-worker.php`), so the package's tests need neither Go nor Rust.
