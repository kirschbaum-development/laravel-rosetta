# Testing

These examples use a Laravel `Tests\TestCase` and the [hand-written job](migration.md#adapt-the-php-job) with `$queue = 'go'` and a single constructor argument, `runId`. Put imports above your test class and assertions inside test methods.

| What you check | Helper | Needs |
|---|---|---|
| The app asks to dispatch the right job, queue and data | `Rosetta::fake()` | Booted PHP app, no broker |
| The wire format stays compatible | `PayloadFixtures` | Reviewed JSON and a reader test in the consumer |
| The Go or Rust port does what the PHP job does | `ForeignWorker`, `PhpWorker` | Redis, the worker, test databases |

## Faking dispatches

```php
use App\Jobs\FindDuplicateContacts;
use Rosetta\Facades\Rosetta;

public function test_it_sends_a_run_to_go(): void
{
    Rosetta::fake();

    FindDuplicateContacts::dispatch(42);

    Rosetta::assertDispatched(FindDuplicateContacts::class, fn (FindDuplicateContacts $job) => $job->runId === 42);
    Rosetta::assertDispatchedOn('go', FindDuplicateContacts::class);
    Rosetta::assertDispatchedWithPayload(FindDuplicateContacts::class, ['run_id' => 42]);
    Rosetta::assertNotDispatched('generate-invoice');
}
```

- **`assertDispatchedOn()`** checks the queue the job would land on: the dispatch's `onQueue()`, then the [job's queue default](queues.md#routing-and-dispatch), then the connection's default queue.
- **`assertDispatchedWithPayload()`** checks the JSON data exactly as it goes over the wire, encoded when the job was dispatched: snake_case keys in any order, lists in order, and exact JSON types (`0.5` isn't `"0.5"`).
- Use **`Rosetta::fake()`** for the portable job's static `dispatch()` and Rosetta facade calls. `Queue::fake()` isn't a substitute. Direct `Queue::connection()->push()` calls bypass the Rosetta fake.

The fake records what the app asked to send. It doesn't prove the job was stored, delivered or run.

## Payload fixtures

A payload fixture is a reviewed JSON file that pins what PHP sends for a job, so that the Go or Rust app's tests can check that they read the same thing:

```php
use App\Jobs\FindDuplicateContacts;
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
- **Older payloads:** check that PHP still reads them with `FindDuplicateContacts::fromPayload(PayloadFixtures::data($path))`.
- **Use values that would show a mistake:** non-zero numbers and non-empty strings, so a renamed field doesn't pass as a zero value.

In `apps/go/jobs/find_duplicate_contacts_test.go`, decode the fixture directly into the job. The relative path starts in the `jobs` package directory:

```go
package jobs

import (
	"encoding/json/v2"
	"os"
	"testing"
)

func TestItReadsThePHPPayload(t *testing.T) {
	file, err := os.ReadFile("../../php/tests/rosetta/find-duplicate-contacts.json")
	if err != nil {
		t.Fatal(err)
	}
	var fixture struct {
		Version int                   `json:"version"`
		Job     string                `json:"job"`
		Data    FindDuplicateContacts `json:"data"`
	}
	if err := json.Unmarshal(file, &fixture); err != nil {
		t.Fatal(err)
	}
	if fixture.Version != 1 || fixture.Data.RunID != 42 || fixture.Job != fixture.Data.JobName() {
		t.Fatalf("unexpected PHP payload: %+v", fixture)
	}
}
```

**Rust:** test decoding end to end with the actual worker. **Separate repositories:** publish the fixtures with the PHP app, such as in a release, rather than reading a sibling directory.

## Running the real Go or Rust worker

`ForeignWorker` runs a registered job in a real Laravel Go or Rust worker. Use disposable Redis and migrated test databases. Here `$runId` is a committed test run in PHP's `crm` connection, and the Go app reads `CRM_DATABASE_URL` for that same database. `sharing()` **only checks** named PHP connections; it doesn't configure the foreign process.

```php
use App\Jobs\FindDuplicateContacts;
use Rosetta\Testing\ForeignWorker;

$run = ForeignWorker::go(base_path('../go'))
    ->usingBinary(env('ROSETTA_WORKER_GO'))
    ->connection('rosetta')
    ->timeout(180)
    ->environment([
        'DATABASE_URL' => 'postgres://postgres@127.0.0.1/worker_go_test',
        'CRM_DATABASE_URL' => 'postgres://postgres@127.0.0.1/crm_test',
    ])
    ->sharing('crm')
    ->run(new FindDuplicateContacts($runId));

$run->assertSucceeded();
```

For Rust use `ForeignWorker::rust(base_path('../rust'))`, the Rust binary variable and its own test database. The process timeout defaults to 120 seconds; allow more time than the job timeout. This helper overrides routing with a unique Redis queue, so test normal routing separately. It doesn't exercise the database queue driver.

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

**The result:** `JobRun` exposes:
- `outcome()`: the last reported outcome, `null` if none, `unfinished` if jobs remain, or `worker error` on non-zero exit
- `error()` and the properties `attempts`, `output`, `remaining`, `exitCode` and `id`
- `assertSucceeded()` and `assertFailed(?string $message)`

The assertions fail closed. Only a last attempt that succeeded, a clean exit and an empty queue pass `assertSucceeded()`. A retry still waiting for its backoff, a job the worker never took, or a crash passes neither assertion, and the message includes the worker's output.

**Its limits:**
- **One run.** It runs until the queue is empty, so a job with a backoff shows as `unfinished`. Retries and idempotency need their own tests.
- **Child jobs:** jobs the job dispatches with no queue land on the run's queue and run too. Jobs sent to other queues don't run.
- **Only the worker's environment is controlled.** A Go or Rust app's code can still fall back to a hardcoded URL for a variable you didn't set: pass every database and service the job uses, and use test credentials.

## Parity tests

A parity test runs the PHP implementation and the port on equivalent data and compares their effects. It can catch timestamp precision and floating-point differences that counts and checksums miss. See the [complete contacts test](https://github.com/kirschbaum-development/laravel-rosetta-demo/blob/main/apps/php/tests/Parity/FindDuplicateContactsParityTest.php). The following sketch uses application-specific helpers: `newRun()` inserts a run, `worker()` configures the worker above, and `runRow()`, `pairs()` and `pairIds()` read comparable, ordered results.

```php
use App\Jobs\FindDuplicateContacts;
use Rosetta\Testing\PhpWorker;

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

**`PhpWorker::run($job)`** runs one in-process attempt without a queue, retries, backoff or timeout:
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

**Keep parity tests out of the default suite.** Run `vendor/bin/phpunit -c phpunit.parity.xml`. `rosetta:port --parity-test` creates a configuration for `tests/Parity` and a failing skeleton. Fill in the TODOs, check the environment in that configuration and exclude `tests/Parity` from the main `phpunit.xml` if it scans all of `tests/`.

**After the migration:** parity tests are useful while the PHP version is a trustworthy reference. When the rollout is done, delete the PHP `handle()` and the parity tests. Keep the payload fixtures, the port's own tests, and a small end-to-end test with `ForeignWorker`.

## In CI

Build each worker once in the job that already tests that app. The PHP parity job then needs no Go or Rust toolchain. Add these steps to your existing GitHub Actions Go job after checkout, setup and tests:

```yaml
- run: go build -o worker-go .
  working-directory: apps/go
- uses: actions/upload-artifact@v4
  with: { name: worker-go, path: apps/go/worker-go }
```

Make the PHP job depend on it (`needs: [go]`). After checkout, Composer install, Redis setup and test database migrations, add:

```yaml
- uses: actions/download-artifact@v4
  with: { name: worker-go, path: workers }
- run: chmod +x workers/worker-go
- run: vendor/bin/phpunit -c phpunit.parity.xml
  working-directory: apps/php
  env:
    ROSETTA_WORKER_GO: ${{ github.workspace }}/workers/worker-go
```

- **Run parity where production runs.** Go may fuse a multiply and an add into one instruction on arm64, which rounds differently from PHP. If production runs on arm64, run the parity job on an arm64 runner too (such as `ubuntu-24.04-arm`), and test values near your thresholds.
- **Use disposable services.** The parity job's Postgres and Redis should hold nothing else, and its credentials should reach nothing else.
