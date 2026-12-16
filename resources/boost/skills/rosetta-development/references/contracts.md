# Rosetta contracts: many shared jobs

`rosetta:port` moves one existing job. Its name and JSON fields come from the PHP class, and you keep the PHP and Go or Rust sides in sync yourself.

Once several jobs are shared, or a job is new, describe each job once as a JSON contract instead. `rosetta:generate` then writes every app's code from it, and `--check` fails CI when that code is stale.

## Files

**`rosetta.json`,** at the monorepo root, lists the apps and where their generated code goes:

```json
{
    "contracts": "contracts",
    "apps": {
        "php":  {"language": "php",  "path": "apps/php/app/Rosetta", "namespace": "App\\Rosetta"},
        "go":   {"language": "go",   "path": "apps/go/jobs", "package": "jobs"},
        "rust": {"language": "rust", "path": "apps/rust/src/jobs", "module": "crate::jobs"}
    }
}
```

An app's name is also its queue: each job goes to its consumer's queue. Set each Go or Rust app's `REDIS_QUEUE` (Redis), `DB_QUEUE` (shared database) or `SQS_QUEUE` (Amazon SQS) to its name.

**`contracts/jobs/{job}.json`** holds one job: its stable name, its PHP class name, the app that runs it, that app's retry policy, and a JSON Schema for its data.

```json
{
    "job": "podcasts.process",
    "class": "ProcessPodcast",
    "consumer": "go",
    "options": { "tries": 3, "backoff": [5, 30], "timeout": 120 },
    "data": {
        "type": "object",
        "required": ["podcast_id"],
        "properties": {
            "podcast_id": { "type": "integer" },
            "requested_at": { "type": "string", "format": "date-time" }
        }
    }
}
```

- **Field names** are snake_case. Fields left out of `required` are optional.
- **Supported types:** `object`, `string`, string `enum`, `string` with `format: date-time`, `integer`, `number`, `boolean`, `array` with `items`, and `$ref` to a shared type in `contracts/types/*.json` (`#/types/Name`).
- **Not supported:** maps, `oneOf`/`anyOf` and recursive types. The generator explains what it rejects.

## Generate

```bash
php artisan rosetta:generate           # or vendor/bin/rosetta generate, without booting Laravel
php artisan rosetta:generate --check   # in CI
```

| App | Generated (don't edit) | Yours, created once |
|---|---|---|
| PHP | `Jobs/*.php`, readonly and dispatchable, with `NAME` and `QUEUE`; `Types/*.php`; `Manifest.php` when PHP consumes jobs | `Handlers/{Job}Handler.php` for jobs PHP consumes |
| Go | `rosetta.gen.go`: structs, `JobName()`, `JobOptions()`, and validation of required fields | `{job}.go` with a `handle(ctx)` method |
| Rust | `rosetta.rs`, with `#[job(name, queue, …)]` | `handlers/{job}.rs` |

**Registering in Go:** set `var All = Rosetta` in `jobs/jobs.go`, or append `Rosetta...` to an existing list.

**Changes:** a breaking change to a job gets a new job name (`podcasts.process.v2`), while adding an optional field is always safe. Rerun `rosetta:generate` after every contract change.

**Reference:** the package's `README.md` covers PHP consumers (`php artisan queue:work rosetta`), the database driver and testing.
