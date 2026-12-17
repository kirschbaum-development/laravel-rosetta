# A Laravel Go app for Rosetta jobs

## Create it

1. **Check the Laravel CLI.** `laravel --version` must print `Laravel CLI`.
   - **If it prints something else** (Laravel Herd's or Composer's installer), check `~/.laravel/bin/laravel --version`. If that's the Laravel CLI, use `~/.laravel/bin/laravel` in place of `laravel` below.
   - **If the CLI isn't installed,** ask the user before installing it. The command is `curl -fsSL https://laravel.com/install.sh | sh`. It needs Go 1.27 or later and Node.js.
2. **Create the app,** usually next to the PHP app, for example in `apps/go` of a monorepo:

   ```bash
   laravel new worker-go --go     # about 30 seconds; no questions asked
   ```

   You get a stock app: its Go module is named `app`, and `jobs.All` (in `jobs/jobs.go`) is an empty list. `rosetta:port` adds the job to it.
3. **Read its `AGENTS.md`.** It lists the app's conventions and how to find the docs for the installed framework version. Follow them when you port the job.

## Connect it

**Shared database queue:** keep `QUEUE_CONNECTION=database`, set `DB_QUEUE=go` and configure the shared portable table as described in the package's `docs/queues.md#database`.

**Amazon SQS:** set `QUEUE_CONNECTION=sqs` and `SQS_QUEUE=go`. Match the AWS region, queue prefix and suffix in `docs/queues.md#amazon-sqs`.

**Redis queue:** use these `.env` settings instead:

```ini
QUEUE_CONNECTION=redis
REDIS_URL=redis://127.0.0.1:6379     # the PHP app's Redis server
REDIS_DB=0                           # the PHP app's REDIS_DB
REDIS_QUEUE=go                       # match the PHP job's destination queue
```

**The app's own database:** `DATABASE_URL` defaults to `postgres://postgres@127.0.0.1/laravel`, a database that may already belong to another project. Before running `migrate` or the app's tests, point it at a database of the app's own; ask the user which one. For example:

```ini
DATABASE_URL=postgres://postgres@127.0.0.1/worker_go
```

Then migrate. `migrate` offers to create the database if it doesn't exist:

```bash
laravel migrate
```

That creates the app's `jobs`, `failed_jobs` and other tables. The app's tests create `<database>_test_N` copies of this database.

**The PHP app's database,** for jobs that read or write it: add a connection named like the PHP one, in `bootstrap/app.go`:

```go
func Options() laravel.Options {
	return laravel.Options{
		// …
		Configure: configure,
	}
}

// configure adds the PHP app's database, which the moved jobs read and write.
func configure(cfg *config.Config, env *config.Env) {
	if cfg.Database.Connections == nil {
		cfg.Database.Connections = map[string]config.Connection{}
	}
	cfg.Database.Connections["crm"] = config.Connection{
		URL: env.String("CRM_DATABASE_URL", "postgres://postgres@127.0.0.1/crm"),
	}
}
```

`config` is `go.laravel.com/config`. If the PHP database isn't PostgreSQL, add its driver to `Drivers` in the same file, such as `mysql.Driver` from `go.laravel.com/db/mysql`, then run `go mod tidy`.

## Use it from the job

- **Select the connection** with `db.Connection(ctx, "crm")`, then use it as usual, for example `db.Table("contacts")`.
- **The job file** (from `rosetta:port`) is `jobs/{job}.go`. It has a `Handle(ctx context.Context) error` method; add a `Failed(ctx context.Context, err error) error` method for PHP's `failed()`.
- **Supporting code** goes in a package per domain, such as `crm/`, imported as `app/crm`.

## Run it

Replace `queue:work redis` below with `queue:work database` for a shared database or `queue:work sqs` for Amazon SQS.

| Where | Command |
|---|---|
| Development | `laravel queue:work redis` in the app's directory, or `laravel dev` (the app, a worker and Vite) |
| Production | `go build -o app . && ./app queue:work redis`, supervised like any queue worker |

**Failed jobs:** `laravel queue:failed` lists them, and `laravel queue:retry` retries them.
