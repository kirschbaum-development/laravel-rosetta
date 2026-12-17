# A Laravel Rust app for Rosetta jobs

## Create it

1. **Check the Laravel CLI.** `laravel --version` must print `Laravel CLI`.
   - **If it prints something else** (Laravel Herd's or Composer's installer), check `~/.laravel/bin/laravel --version`. If that's the Laravel CLI, use `~/.laravel/bin/laravel` in place of `laravel` below.
   - **If the CLI isn't installed,** ask the user before installing it. The command is `curl -fsSL https://laravel.com/install.sh | sh`. It needs Rust 1.99 or later and Node.js.
2. **Create the app,** usually next to the PHP app, for example in `apps/rust` of a monorepo:

   ```bash
   laravel new worker-rust --rust   # about a minute, mostly compiling; no questions asked
   ```

   You get a stock app: its library crate is named `app`, and it has no `src/jobs` module. `rosetta:port` creates `src/jobs/`, adds the job to `src/jobs/mod.rs`, and declares `pub mod jobs;` in `src/lib.rs`. Jobs register themselves through their `#[job]` attribute.
3. **Read its `AGENTS.md`.** It lists the app's conventions and how to find the docs for the installed framework version. Follow them when you port the job.

## Connect it

**Shared database queue:** keep `QUEUE_CONNECTION=database`, set `DB_QUEUE=rust` and configure the shared portable table as described in the package's `docs/queues.md#database`.

**Amazon SQS:** enable the `sqs` feature on `laravel-rust`, set `QUEUE_CONNECTION=sqs` and `SQS_QUEUE=rust`. Match the AWS region, queue prefix and suffix in `docs/queues.md#amazon-sqs`.

**Redis queue:** use these `.env` settings instead:

```ini
QUEUE_CONNECTION=redis
REDIS_URL=redis://127.0.0.1:6379     # the PHP app's Redis server
REDIS_DB=0                           # the PHP app's REDIS_DB
REDIS_QUEUE=rust                     # match the PHP job's destination queue
```

**The app's own database:** `DATABASE_URL` defaults to `postgres://postgres@127.0.0.1/laravel`, a database that may already belong to another project. Before running `migrate` or the app's tests, point it at a database of the app's own; ask the user which one. For example:

```ini
DATABASE_URL=postgres://postgres@127.0.0.1/worker_rust
```

Then migrate. `migrate` offers to create the database if it doesn't exist:

```bash
laravel migrate
```

That creates the app's `jobs`, `failed_jobs` and other tables. The app's tests create `<database>_test_N` copies of this database.

**The PHP app's database,** for jobs that read or write it: add a connection named like the PHP one, in `src/config/database.rs`, before `database` is returned:

```rust
// The PHP app's database, which the moved jobs read and write.
let crm_url: Option<String> = env.get("CRM_DATABASE_URL");
database.add_connection(
    "crm",
    ConnectionConfig::new(crm_url.unwrap_or_else(|| "postgres://postgres@127.0.0.1/crm".to_owned())),
);
```

If the PHP database isn't PostgreSQL, enable its feature on `laravel-rust` in `Cargo.toml`, such as `database-mysql`.

## Use it from the job

- **Select the connection** with `db::table("contacts").connection("crm")`.
- **The job file** (from `rosetta:port`) is `src/jobs/{job}.rs`. It has an `async fn handle(self) -> laravel::Result<()>` in its `#[job(...)]` impl; add an `async fn failed(self, error: &laravel::Error)` there for PHP's `failed()`.
- **Run CPU-heavy work off the async runtime** with `laravel::task::spawn_blocking(move || …).await?`.
- **Supporting code** goes in a module per domain, such as `src/crm/`, declared in `src/lib.rs`.

## Run it

Replace `queue:work redis` below with `queue:work database` for a shared database or `queue:work sqs` for Amazon SQS.

| Where | Command |
|---|---|
| Development | `laravel queue:work redis` in the app's directory, or `laravel dev` (the app, a worker and Vite) |
| Production | `cargo build --release`, then the release binary with `queue:work redis`, supervised like any queue worker |

Build in release mode whenever you measure speed: debug builds of Rust are many times slower.

**Failed jobs:** `laravel queue:failed` lists them, and `laravel queue:retry` retries them.
