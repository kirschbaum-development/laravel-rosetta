# Contracts

Use contracts for new jobs or when several apps need to agree on the same payload. For a single existing PHP implementation, [port it directly](migration.md). Don't generate a second definition of an already registered job.

## Describe the apps and jobs

Create `rosetta.json` at the monorepo root. Paths are relative to this file. Remove targets you don't need:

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

Create `contracts/jobs/podcasts.process.json`. The consumer's app name is the default queue. To override it, set `"queue"` and change the worker's listening queue to match.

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

Define the referenced enum in `contracts/types/Language.json`:

```json
{"type": "string", "enum": ["en", "pt-BR"]}
```

Shared types (objects and string enums) live in `contracts/types/*.json` and are referenced as `#/types/Name`. Use unique PascalCase type names. Retry options include `tries`, `backoff` (seconds or a list of seconds), `timeout`, `retry_for` (both in seconds) and `max_errors`.

For a Laravel Rust consumer, omit `tries`, `max_errors`, `timeout` and `retry_for` to use the worker's defaults, or set each to a positive integer. A backoff of zero is valid.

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

## Generate and register

Run from `apps/php`. Artisan searches upward for `rosetta.json`, or accepts `--config=path/to/rosetta.json` and `ROSETTA_CONFIG_FILE`.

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

**Implement the handler before sending traffic.** Generated handler stubs can return success without doing work. Generation writes files, but the app must load them:

- **Go:** in `jobs/jobs.go`, replace an empty `var All = []any{}` with `var All = Rosetta`. For existing jobs, include both, for example `var All = append([]any{LocalJob{}}, Rosetta...)` if `LocalJob` is your existing job. Confirm the app bootstrap uses `Jobs: jobs.All`. Implement `handle` in `jobs/process_podcast.go`.
- **Rust:** declare `pub mod jobs;` in `src/lib.rs` (or the crate root). If `src/jobs/mod.rs` already existed, add `pub mod handlers;` and `pub mod rosetta;` there if missing. The `#[job]` code registers when compiled. Make sure the crate includes `serde` with derive support.
- **PHP:** `App\Rosetta\Manifest` registers handlers automatically when PHP consumes a job. Adjust `ROSETTA_MANIFEST` for another namespace. A PHP app that only sends jobs doesn't need a manifest. See [PHP handlers](queues.md#php-handlers).
- **TypeScript:** types only; there is no runtime validation or worker.

## Dispatch and verify

After [connecting the apps](queues.md), rebuild and start the Go consumer with `laravel queue:work redis --queue=go` in `apps/go`. Dispatch in PHP:

```php
use App\Rosetta\Jobs\ProcessPodcast;
use App\Rosetta\Types\Language;

ProcessPodcast::dispatch(podcastId: 42, language: Language::En);
```

PHP sends `{"podcast_id":42,"language":"en","requested_at":null}`. Verify the handler's effects, not just the worker exit status. Generated readers check required fields, types and enum values. Test invalid inputs on the actual consumer; a hand-written decoder may accept missing values.

## Evolve the contract

Commit generated files alongside the schema. In CI, run `php artisan rosetta:generate --check` or `vendor/bin/rosetta check`, then build and test each app. The freshness check doesn't verify registration or handler behavior.

For additive changes, deploy readers that tolerate missing fields before sending new data. New enum values can break older readers. For an incompatible change introduce a new job name and class, such as `podcasts.process.v2` and `ProcessPodcastV2`. Keep both consumers available until old jobs and retries drain.
