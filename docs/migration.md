# Migrate an existing PHP job

Pick a job where CPU time matters. Record its inputs, runtime, writes and failure behavior before changing it. If most time goes to the database or an HTTP request, changing languages may have little effect. See the [standalone contacts demo](https://github.com/kirschbaum-development/laravel-rosetta-demo#how-it-works) for a worked migration.

## Prepare the worker

Follow the [installation instructions](../README.md#move-your-first-job) in the PHP app. Check that `laravel --version` reports **Laravel CLI**. If it resolves to the Composer or Herd installer, try `~/.laravel/bin/laravel --version` and use that executable for the worker commands. From `apps/`, alongside `php/`, run **one** of:

```bash
laravel new go --go
laravel new rust --rust
```

Choose a dedicated `DATABASE_URL` for the worker's own tables before running `laravel migrate` in that app. Connect the [queue transport](queues.md) and separately configure access to any business data the job reads or writes. For example, add a named `crm` connection backed by `CRM_DATABASE_URL` in the worker. Sharing Redis doesn't share the PHP database configuration.

The package includes [Go setup](../resources/boost/skills/rosetta-development/references/go-app.md) and [Rust setup](../resources/boost/skills/rosetta-development/references/rust-app.md) with toolchain requirements, connection examples and production build commands.

## Adapt the PHP job

Replace `ShouldQueue` with `Rosetta\Contracts\PortableJob` and Laravel's `Queueable` or `Dispatchable` with `Rosetta\Concerns\Portable`. Both dispatch traits define `dispatch()`. Keep the original methods for comparison and rollback. Here is the dispatch side of `app/Jobs/FindDuplicateContacts.php`:

```php
namespace App\Jobs;

use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;

final class FindDuplicateContacts implements PortableJob
{
    use Portable;

    public const TIMEOUT = 150;

    public string $queue = 'go';

    public function __construct(public int $runId) {}

    // Keep your existing handle() and failed() here during migration.
}
```

- `jobName()` uses `NAME` if set, otherwise the kebab-case class name. Pin `public const NAME = 'find-duplicate-contacts';` before a class rename.
- `toPayload()` reads a property for each constructor parameter. Promoted properties work directly. `new FindDuplicateContacts(42)` sends `{"run_id":42}` as its data. Additional parameters with defaults are **also sent**, even if the caller omitted them.
- `fromPayload()` checks snake_case fields and fills omitted optional arguments from their defaults. Use `int`, `float`, `string`, `bool`, JSON-compatible `mixed` or `array`, backed enums, `DateTimeInterface` dates (UTC RFC 3339), nested `Rosetta\Contracts\PortableData` classes using `Portable`, or their nullable forms. Pass model IDs and resolve dependencies inside the handler. Replace unsupported types, variadics and unions before porting.
- Set `$queue` to the worker's queue on Laravel 12 or 13. On Laravel 13 you can also use `#[Queue('go')]` on the class with `use Illuminate\Queue\Attributes\Queue;`. An existing `QUEUE` constant [takes precedence](queues.md#routing-and-dispatch) over both.
- Check [reservations](queues.md#timeouts-and-retries), especially if PHP will run a fallback. For the 150-second timeout above use, for example, `ROSETTA_RETRY_AFTER=180`.
- Review PHP-only features such as job middleware, unique locks and chains. The portable worker calls a handler through the container; it doesn't run the serialized PHP job pipeline.
- Use positive retry limits and timeouts. `rosetta:port` stops before writing if zero tries, timeout or exception limits would change meaning on the target, or if a Rust port would get a zero retry window. A zero backoff is fine: it means retry immediately.

## Scaffold the port

Once the PHP class is portable, `rosetta:port` starts the move to a Go or Rust app:

```bash
php artisan rosetta:port FindDuplicateContacts ../go --parity-test
```

It does three things:

1. **Writes the job's file in the target app.** That's the part that must match the PHP class exactly, so it's derived from the class rather than left to an agent:
   - the struct, with the job's name and the PHP constructor's field names
   - supported constructor defaults via `UnmarshalJSON` in Go or `#[serde(default = …)]` functions in Rust. Review arrays, nested types and enum validation by hand.
   - retry settings from `TRIES`, `TIMEOUT`, `BACKOFF` and `MAX_ERRORS`, falling back to public instance property defaults `$tries`, `$timeout`, `$backoff` and `$maxExceptions` (integers, or also an integer list for backoff). Use `RETRY_FOR` for a retry window in seconds. Check dynamic policies yourself.
   - a handler that fails with "not ported yet"

   It keeps an existing job file unless you pass `--force`, which replaces your handler too.
2. **Attempts registration** in the target app. Check the result even when the command exits successfully.
3. **Writes a prompt for your coding agent** to port the logic, in `storage/rosetta/port-{job}-{go|rust}.md`. The prompt has:
   - the job's payload and queue, and whether the target's worker reads that queue
   - the PHP code the job uses: the job class and the app classes it references, followed a few levels deep
   - the database connection and the tables the code touches, with their columns read from the database
   - the target app's conventions: its `AGENTS.md`, and how to port `failed()`
   - rules for a faithful port: the same steps and algorithm, no added concurrency, and the PHP behaviors that differ in Go or Rust (byte strings, integer division, whole-second timestamps, 14-digit floats in the database, and others)
   - a step to test the payload against the job's payload fixture, when `tests/rosetta/{job}.json` exists (see [Testing](testing.md#payload-fixtures))
   - an instruction to **keep** the PHP `handle()` and `failed()`. They're the reference the port is compared with, and a fallback during the rollout. Remove them once the port is trusted.

**`--parity-test`** creates `tests/Parity/{Job}ParityTest.php` and `phpunit.parity.xml` if missing. Complete the test data, database setup and comparisons. See [Parity tests](testing.md#parity-tests).

`ForeignWorker` requires a test Redis instance even for apps using database queues or SQS. Check the generated `->connection('rosetta')` points at your test Redis or select a custom portable Redis connection. Keep the process timeout above the job timeout, e.g. `->timeout(180)` for a 150-second job.

## Check registration

- **Go:** check `jobs/find_duplicate_contacts.go` and add `FindDuplicateContacts{},` to the `jobs.All` slice in `jobs/jobs.go` if missing. Confirm `bootstrap/app.go` passes `Jobs: jobs.All` to the framework. Implement `Handle(ctx context.Context) error`; remove the placeholder error and unused imports.
- **Rust:** check `src/jobs/find_duplicate_contacts.rs`, `pub mod find_duplicate_contacts;` in `src/jobs/mod.rs` and `pub mod jobs;` in `src/lib.rs` (or the binary crate root). The `#[job]` implementation must be compiled to register. Replace the placeholder in `async fn handle(self)` and move CPU-intensive work off the async runtime.

For either target, port `failed()` too. Run the app's tests and build (`go vet ./...`, `go test ./...`, `go build ./...` or `cargo clippy`, `cargo test`, `cargo build --release`). Run the PHP comparison against the rebuilt worker. After a hand-written port, keep the name, fields, defaults and queue aligned yourself or adopt [contracts](contracts.md).

## AI agents

You can ask an agent: “From `apps/php`, run `php artisan rosetta:port FindDuplicateContacts ../go --parity-test`. Read the generated prompt, implement the handler, verify registration and complete the parity test.” The command itself writes local files; it doesn't invoke a model.

**Run by a coding agent,** the command tells the agent to read the prompt and carry on, so asking your agent to run `rosetta:port` is enough. It detects agents with [`laravel/agent-detector`](https://github.com/laravel/agent-detector), from the environment variables they set (`CLAUDECODE`, `AI_AGENT`, `CURSOR_AGENT`…). It points the agent at the file instead of printing the prompt, for two reasons:
- **The prompt contains code.** Console output for agents can be reformatted to save tokens (`laravel/pao` collapses whitespace).
- **Long output gets cut short.** Agents' shell tools truncate long output.

**Run from a normal terminal,** it prints the command to hand the prompt to your agent, from the repository's root:

```bash
claude "$(cat apps/php/storage/rosetta/port-find-duplicate-contacts-go.md)"
```

### Laravel Boost

Rosetta ships a [Laravel Boost](https://laravel.com/docs/boost) skill, `rosetta-development`, plus a short guideline that points agents to it. With them, a request like *"set up Rosetta for the FindDuplicateContacts job, to run in Go"* is enough. The agent follows a checklist:

1. **Checks that the job can move:** its constructor types, and what `handle()` touches.
2. **Records a baseline** from the PHP job.
3. **Installs Rosetta.**
4. **Finds the Go or Rust app, or creates one** with `laravel new --go` or `--rust`. The skill has the Laravel CLI's requirements, and the steps to configure a new app.
5. **Connects the apps:** a dedicated queue on Redis, a shared database or [Amazon SQS](queues.md#amazon-sqs), plus any business data the job uses.
6. **Makes the PHP job portable.**
7. **Runs `rosetta:port` and ports the logic,** keeping the PHP `handle()` as the reference. It uses `--parity-test` when the project can run parity tests.
8. **Checks the port:** the port's own tests, a payload fixture, and a parity test or an end-to-end run compared with the baseline.
9. **Tells you what changes in production,** and how to roll the job out gradually.

To install them, run `php artisan boost:install` (or `boost:update`) and select `kirschbaum-development/laravel-rosetta` in the list of third-party packages. Without prompts, add the package to `boost.json` first:

```json
{
    "packages": ["kirschbaum-development/laravel-rosetta"]
}
```

See the [bundled skill](../resources/boost/skills/rosetta-development/SKILL.md).

## Rolling out

Tests show that a port is faithful on test data. For a job that matters, roll it out gradually:

1. **Deploy the Go or Rust worker first.** Drain existing serialized jobs on their original connection with compatible PHP code. Include delayed jobs and outstanding retries in the plan. Rosetta doesn't convert a backlog.
2. **Keep the PHP version runnable.** With the job's `handle()` still in place, `Rosetta::handleHere(FindDuplicateContacts::class)` (in a service provider) lets PHP's own worker run it from its own queue:

   ```php
   use App\Jobs\FindDuplicateContacts;

   FindDuplicateContacts::dispatch($runId)->onQueue($useGo ? 'go' : 'php');
   ```

   ```bash
   php artisan queue:work rosetta --queue=php           # Redis
   # Or, for the shared database:
   php artisan queue:work rosetta-database --queue=php
   # Or, for Amazon SQS:
   php artisan queue:work rosetta-sqs --queue=php
   ```

3. **Send a small share of new dispatches to the port,** and watch its failure rate, its queue's age, its duration, and the results.
4. **Switch new dispatches back if anything looks wrong.** Never re-run a job in PHP automatically because the worker failed or timed out: it may have written part of its results. Decide case by case.
5. **Retire the PHP version** after the fallback queue drains and the rollback window closes. Remove `handleHere()`, `handle()`, `failed()` and the parity tests. Keep the portable dispatch class, payload fixtures and worker tests.
