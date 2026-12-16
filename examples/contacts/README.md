# Find duplicate contacts in PHP, Go and Rust

To try the published package, use the [standalone demo](https://github.com/kirschbaum-development/laravel-rosetta-demo). This copy tests the local Rosetta checkout in the [interoperability workflow](../../.github/workflows/interop.yml).

Run one portable Laravel job on three workers. The [PHP dashboard](apps/php/app/Http/Controllers/DuplicatesController.php)
creates a run in PostgreSQL and sends `find-duplicate-contacts` with `{"run_id":42}`
to the selected Redis queue:

```php
FindDuplicateContacts::dispatch($runId)->onQueue($engine);
```

The [PHP job](apps/php/app/Jobs/FindDuplicateContacts.php), [Go port](apps/go/jobs/find_duplicate_contacts.go)
and [Rust port](apps/rust/src/jobs/find_duplicate_contacts.rs) read the same contacts,
compare names starting with the same letter and save pairs scoring at least
0.93 on Jaro-Winkler similarity. Only PHP depends on Rosetta. Composer links
the package at the root of this checkout.

## Run

Use a repository checkout with Bash, PHP 8.3+ (PhpRedis, PDO PostgreSQL and
PDO SQLite), Composer, Go 1.27 and Rust 1.99+ with Cargo. Start disposable
PostgreSQL and Redis instances. The scripts expect PostgreSQL at `127.0.0.1:5432`
as `postgres` without a password, `psql` and `createdb` on your path, and
Redis at `127.0.0.1:6379` with databases 6 (demo) and 13 (parity) available.

**Setup reseeds the CRM**, replacing contacts, runs and pairs. Reserve
`rosetta_crm`, `rosetta_go`, `rosetta_rust` and their `_test` counterparts
for this example. Wait for queued and running jobs to finish before rerunning
setup. The seeder refuses to replace active demo runs. Contact IDs restart
for reproducible comparisons; run IDs keep increasing so old queue messages
cannot pick up a new search.

```bash
cd examples/contacts
bin/setup
bin/demo
```

Open <http://localhost:8800>. Choose **Find duplicates in PHP**, wait for
`finished`, then repeat for **Go** and **Rust**. Ctrl-C stops the server and
workers. Restart `bin/demo` without setup to keep your run history.

### Database setup

`bin/setup` migrates the workers against fixed local URLs. PHP records its
framework migrations in SQLite and the CRM migration in PostgreSQL. To run
just those migrations from `apps/php` after setup, use both commands:

```bash
php artisan migrate --database=sqlite --path=database/migrations/sqlite
php artisan migrate --database=crm --path=database/migrations/2026_12_07_000001_create_crm_tables.php
```

Use `APP_ENV=local` with `rosetta_crm` for the demo. The migration and seed
guards check the effective host and database, including `CRM_DATABASE_URL`
overrides. Only loopback hosts are accepted. Leave URL query options unset.

## Benchmark

The deterministic seed creates 20,000 contacts and 17,312,117 candidate
pairs. For a quick smoke test use `CRM_CONTACTS=1500 bin/setup` instead.

1. Run one worker at a time. Warm each up once, then take the median of
   three runs per language on the same machine with the same seed.
2. Compare **Matching** for the algorithm alone. **Total** includes queue
   wait, reads and writes; timestamps have second-level precision. The
   dashboard shows the last 12 runs.
3. Compare duplicate counts and checksums. The reference seed produced
   181,231 matches and checksum `892659851`. The checksum covers ordered
   pair IDs, not scores. Use the parity suite for an exact comparison.

To verify the [README benchmark](../../README.md#one-job-three-workers) on the full dataset, substitute the three finished run IDs from the dashboard below. Run this query on the demo CRM. `matching_pairs` should be 181,231 and `differences` should be zero. It checks both contact IDs and the stored score, including missing or repeated pairs.

```sql
WITH results AS (
    SELECT contact_id, duplicate_id, score, COUNT(*) AS copies,
           COUNT(DISTINCT dedupe_run_id) AS runs
    FROM duplicate_pairs
    WHERE dedupe_run_id IN (1, 2, 3)
    GROUP BY contact_id, duplicate_id, score
)
SELECT COUNT(*) FILTER (WHERE runs = 3 AND copies = 3) AS matching_pairs,
       COUNT(*) FILTER (WHERE runs <> 3 OR copies <> 3) AS differences
FROM results;
```

## Check parity

After setup, from `examples/contacts`:

```bash
cd apps/php
vendor/bin/phpunit
ROSETTA_WORKER_GO="$PWD/../go/worker-go" \
ROSETTA_WORKER_RUST="$PWD/../rust/target/release/rust-app" \
vendor/bin/phpunit -c phpunit.parity.xml
```

The [parity suite](apps/php/tests/Parity/FindDuplicateContactsParityTest.php)
reseeds `rosetta_crm_test` with 1,500 contacts plus three known cases. It
compares run metadata, every ordered pair and the stored score against PHP,
then checks failure handling for an empty name. Omit the two binary overrides
to rebuild from source. Run the worker unit tests with `go test ./...` in
`apps/go` and `cargo test --locked --release --lib` in `apps/rust`.

For an isolated test run, set `CRM_DB_DATABASE=rosetta_custom_crm_test`,
`GO_TEST_DATABASE_URL` and `RUST_TEST_DATABASE_URL` before invoking PHPUnit.
Use separate local `rosetta_*_test` databases and migrate the two worker
databases first. In `testing`, the demo database itself is rejected. If
`CRM_DATABASE_URL` is set, its resolved credentials, host, port and database
also determine the CRM connection passed to both workers.
