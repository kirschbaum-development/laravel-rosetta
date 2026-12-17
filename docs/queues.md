# Queues and workers

A **connection** chooses where a job is stored. A **queue** chooses which workers can take it. The **job name** tells the worker which registered handler to run. Workers reserve jobs before looking up their names, so give each consumer its own queue. All workers on a queue must understand every job sent there.

## Redis

After [installation](../README.md#move-your-first-job), use the same Redis endpoint, credentials and logical database in each app. For example, in both `.env` files:

```dotenv
REDIS_URL=redis://127.0.0.1:6379
REDIS_DB=0
```

In the **Go** app add:

```dotenv
QUEUE_CONNECTION=redis
REDIS_QUEUE=go
```

Use `REDIS_QUEUE=rust` in Rust. Run `laravel queue:work redis` in the consuming app after [registering the job](migration.md#check-registration). Configure the worker's own database for failed jobs and any connections its business logic needs.

In **PHP**, Rosetta defines these entries unless you supply your own:

- `database.redis.rosetta`: a copy of `database.redis.default` with an empty prefix. The driver rejects prefixed keys. Use distinct databases or queue names to isolate projects.
- `queue.connections.rosetta`: the `rosetta-redis` driver on that Redis connection. Keep `QUEUE_CONNECTION` for Laravel's regular queues. Serialized PHP jobs and portable jobs use incompatible storage.

For PHP consumers, set `ROSETTA_QUEUE=php` and run `php artisan queue:work rosetta`. You can always select a queue explicitly with `--queue=php`.

## Database

The portable table has UTC date/time columns with microsecond precision. **Don't point Rosetta at Laravel PHP's native `jobs` table**, which stores integer timestamps. Use an existing Go/Rust portable table or create one once, with a single app owning its migrations.

For example, configure a database connection named `shared` in PHP's `config/database.php` under `connections`. It must reach the same database and schema as the worker, without a table prefix. An existing connection such as `pgsql` works too: replace `shared` below with its name.

**PHP `.env`:**

```dotenv
ROSETTA_DB_CONNECTION=shared
ROSETTA_DB_TABLE=portable_jobs
ROSETTA_CONNECTION=rosetta-database
ROSETTA_QUEUE=php
```

`ROSETTA_DB_CONNECTION` enables the queue connection. `ROSETTA_CONNECTION` makes portable dispatches use it instead of Redis. To switch just one dispatch, use `->onConnection('rosetta-database')` instead of setting `ROSETTA_CONNECTION`.

**For a new table**, generate and run the migration in PHP. Pass both options explicitly; the command defaults to the default database and `jobs`. The generated migration selects `shared` itself.

```bash
php artisan config:clear
php artisan rosetta:table --connection=shared --table=portable_jobs
php artisan migrate
```

If the Go or Rust app already created a compatible table, skip creation and use its actual table name in both apps. Keep each app's failed-job storage configured separately.

Laravel Rust and Laravel Go 0.3.0 and later changed how workers reserve rows. The table layout is unchanged. Rosetta tests PostgreSQL 17. On other engines, check that your framework and database version support the reservation query (for example, `SKIP LOCKED` on MySQL or `RETURNING` on SQLite).

**Go or Rust `.env`:** configure a named database connection to that same database in the worker app first. Here it is also called `shared`:

```dotenv
QUEUE_CONNECTION=database
DB_QUEUE_CONNECTION=shared
DB_QUEUE_TABLE=portable_jobs
DB_QUEUE=go
```

For Rust use `DB_QUEUE=rust`. If the worker uses its default database for the queue, leave `DB_QUEUE_CONNECTION` unset. Start the appropriate worker in each **consuming** app:

```bash
# Go app
laravel queue:work database --queue=go
# Rust app
laravel queue:work database --queue=rust
# PHP app
php artisan queue:work rosetta-database --queue=php
```

Changing connections doesn't move pending jobs. Drain the old queue, refresh cached configuration and restart long-running workers when switching.

Use separate queue names for each consumer, even when they share a table. Laravel Rust and Laravel Go database workers can reclaim a reservation after 60 seconds without renewal. A longer `ROSETTA_RETRY_AFTER` in PHP doesn't change their cutoff. Stop the old consumer and let active jobs finish before switching a queue to another worker.

## Amazon SQS

Create a queue for each consumer in AWS first. For example, PHP can send to `go` and receive on `php`. Keep serialized PHP jobs on separate queues. Give producers `sqs:SendMessage` and workers `sqs:ReceiveMessage`, `sqs:ChangeMessageVisibility` and `sqs:DeleteMessage`. Workers forwarding long delays also need `sqs:SendMessage`.

**PHP:** install the optional AWS SDK. Rosetta reuses the region, credentials, prefix and suffix from Laravel's `queue.connections.sqs` and defines `rosetta-sqs` unless you supply it yourself.

```bash
composer require aws/aws-sdk-php
```

```dotenv
ROSETTA_CONNECTION=rosetta-sqs
ROSETTA_QUEUE=php
```

Keep `QUEUE_CONNECTION` and `SQS_QUEUE` in PHP for ordinary Laravel jobs. For just one portable dispatch, use `FindDuplicateContacts::dispatch(42)->onConnection('rosetta-sqs')->onQueue('go')`.

**Both apps:** use the same AWS region, account prefix and optional `SQS_SUFFIX`. Replace the example account ID. Configure credentials for each app using an IAM role or the usual AWS environment variables. An empty prefix requires `sqs:GetQueueUrl` to resolve queue names.

```dotenv
AWS_DEFAULT_REGION=us-east-1
SQS_PREFIX=https://sqs.us-east-1.amazonaws.com/123456789012
```

**Go or Rust:** set the worker's connection and queue. For Rust, enable the `sqs` feature on `laravel-rust` in `Cargo.toml` and rebuild.

```dotenv
QUEUE_CONNECTION=sqs
SQS_QUEUE=go
```

```bash
# In the Go app (use --queue=rust and SQS_QUEUE=rust for Rust)
laravel queue:work sqs --queue=go
# In the PHP app, only if it consumes portable jobs
php artisan queue:work rosetta-sqs --queue=php
```

- **Standard queues:** delays longer than 15 minutes use the Go/Rust `available_at` envelope. A worker forwards the message in hops of up to 15 minutes until it's due.
- **FIFO:** include `.fifo` in the queue name. Each PHP dispatch defaults to the physical queue name as its message group and a fresh deduplication ID. FIFO doesn't support per-message dispatch delays.
- **Retries:** PHP sets visibility to `ROSETTA_RETRY_AFTER` on receipt. Release and renewal change visibility in place. SQS limits visibility to 12 hours from receipt. Attempts use `ApproximateReceiveCount`. Queue counts are approximate and need `sqs:GetQueueAttributes`; clearing uses `sqs:PurgeQueue`.
- **Payloads:** keep the encoded SQS message within 1 MiB. Rosetta doesn't share cache-backed overflow payloads. Leave overflow disabled on the workers and send IDs for large inputs.

## Routing and dispatch

PHP resolves the connection and queue independently, in this order:

| | Per dispatch | Job definition | Fallback |
| --- | --- | --- | --- |
| Connection | `onConnection()` | `CONNECTION` | `ROSETTA_CONNECTION`, normally `rosetta` |
| Queue | `onQueue()` | `QUEUE`, then `#[Queue]` (Laravel 13), then `$queue` | Selected connection's default queue |

For hand-written jobs, use `public string $queue = 'go';` on Laravel 12 or 13. On Laravel 13 you can also import `Illuminate\Queue\Attributes\Queue` and put `#[Queue('go')]` above the class. For backward compatibility, an existing `QUEUE` constant wins over either default. [Contracts](contracts.md) still generate `QUEUE` from `queue` or the consumer's app name. `FindDuplicateContacts::dispatch(42)->onQueue('rust')` overrides all job defaults for that dispatch.

Dispatch, `rosetta:list` and `rosetta:port` read defaults from the class. A constructor parameter named `$queue` is payload data. For a destination chosen at runtime, use `->onQueue($destination)` at dispatch time. Assigning `$this->queue` in the constructor won't change routing.

Rosetta's auto-configured connections default to `ROSETTA_QUEUE`, then the **local** generated manifest's app name, then `default`. That default affects both unqualified dispatches and PHP workers. It doesn't discover the remote app.

These are alternative ways to send the [example job](migration.md#adapt-the-php-job):

```php
use App\Jobs\FindDuplicateContacts;
use Illuminate\Support\Facades\Queue;
use Rosetta\Facades\Rosetta;

FindDuplicateContacts::dispatch(runId: 42)->delay(60)->afterCommit();

$id = Rosetta::dispatch(new FindDuplicateContacts(42))->send();

Rosetta::dispatchNamed('find-duplicate-contacts', ['run_id' => 42])->onQueue('go');

Queue::connection('rosetta')->push('find-duplicate-contacts', ['run_id' => 42], 'go');
```

`send()` submits the pending dispatch and returns its ID; otherwise submission happens when the pending object is destroyed. Use `afterCommit()` when a separate process needs newly written rows. For dispatch by name, supply the complete wire data and destination: a producer-only job class may have no registry entry. Direct `Queue` calls choose their connection explicitly.

## PHP handlers

For a hand-written job with its own `handle()`, register it in `AppServiceProvider::boot()`:

```php
use App\Jobs\FindDuplicateContacts;
use Rosetta\Facades\Rosetta;

public function boot(): void
{
    Rosetta::handleHere(FindDuplicateContacts::class);
}
```

The worker hydrates the job and calls `handle()` through the container. Registration does **not** redirect dispatches. Use `FindDuplicateContacts::dispatch(42)->onQueue('php')` to select the PHP worker.

For generated jobs, implement the handler listed in `App\Rosetta\Manifest`. Set `ROSETTA_MANIFEST` for a different class. To add a raw handler without a generated type, register `Rosetta::handle('reports.build', BuildReport::class)` in `boot()` and implement `handle(array $data)` in your `BuildReport` class. You can also map names to handler classes in `config/rosetta.php` under `handlers` after `php artisan vendor:publish --tag=rosetta-config`.

Handlers can request the typed job (when registered), `array $data`, `Rosetta\Payload` or `Rosetta\Jobs\RosettaJob` for `attempts()` and `release()`. An optional `failed()` can also request `Throwable $exception`. Unknown jobs and invalid payloads fail without retry; don't rely on a typed failure hook if hydration failed.

Run `php artisan rosetta:list` to inspect names, queues, handlers and policies. It also scans `app/` for portable classes, so a listed class alone doesn't mean a handler is registered. Check **Handled here by** for PHP and the worker's own registry for Go or Rust.

## Timeouts and retries

Retry policy belongs to the consumer. It isn't part of the JSON. PHP uses the job definition and Laravel worker defaults; `queue:failed` and `queue:retry` work with PHP's failed-job provider. Inspect failures in the app that ran the job.

PHP doesn't automatically renew a running reservation. Set `ROSETTA_RETRY_AFTER` (positive seconds, default `90`) **longer than the longest effective PHP job timeout** on the connection, with room for the worker to stop. For example, use `ROSETTA_RETRY_AFTER=180` with `php artisan queue:work rosetta --queue=php --timeout=150` and jobs whose timeouts don't exceed 150 seconds. Job-level timeouts can override the CLI. Set `retry_after` directly on custom connections. Make writes safe to repeat after a crash or expired reservation.

`php artisan rosetta:list` warns when a registered PHP job disables its timeout or reaches the configured reservation. Check CLI defaults and queue overrides separately. For work processed in chunks, all three drivers expose `$queueJob->renew()` on the injected `RosettaJob`. Renew before expiry and stop processing if it returns `false`: another worker may own the job. Renewal doesn't extend the worker timeout.

## Portable format

Instead of PHP's serialized `data.command`, a portable v1 job stores a stable name, UUID, JSON data and dispatch time in Unix seconds:

```json
{"version":1,"id":"01a25108-7c3e-7b52-9f1d-2e6a0c4b8d71","job":"find-duplicate-contacts","data":{"run_id":42},"dispatched_at":1796645100}
```

Redis uses `queues:{go}` for ready IDs, `:payloads` and `:attempts` hashes, `:delayed` and `:reserved` sorted sets, and `:notify` for blocking workers. PHP guards database claims with `attempts`; release updates the row in place.

**Unique jobs:** Laravel Rust and Laravel Go 0.4.0 can attach a `unique` lock to a job. Keep those jobs on a queue consumed by the originating framework. Rosetta can't release its cache lock. A PHP worker fails the job before calling the handler; if this happens, check the lock in the originating app before dispatching again.

Rosetta rejects unsupported envelope versions. When upgrading Go or Rust, check the [captured payloads](../tests/Fixtures/payloads) against fresh samples and run a real dispatch in each direction you use. Version your own breaking changes separately, with a new job name and a handler for old messages until they drain.
