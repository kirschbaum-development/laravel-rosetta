<?php

namespace Rosetta\Porting;

/**
 * The prompt rosetta:port writes for a coding agent: what the job is, what's
 * already done, the rules for a faithful port, the database it uses, and the
 * PHP code to port.
 */
final class PortPrompt
{
    /**
     * @param  string  $root  paths in the prompt are relative to this directory
     * @param  bool  $registered  whether rosetta:port registered the job in the target app
     * @param  string|null  $fixture  the job's payload fixture in the PHP app, if it has one
     * @param  ParityTest|null  $parity  the parity test rosetta:port wrote, with --parity-test
     */
    public function __construct(
        private readonly JobSource $job,
        private readonly TargetApp $app,
        private readonly string $root,
        private readonly bool $registered,
        private readonly string $timezone,
        private readonly ?string $fixture = null,
        private readonly ?ParityTest $parity = null,
    ) {}

    public function render(): string
    {
        $go = $this->app->language === 'go';
        $lang = $this->app->label();
        $class = $this->job->shortName();
        $jobFile = $this->path($this->app->jobFile($this->job));
        $registry = $this->path($this->app->registryFile());
        $appPath = $this->path($this->app->path);
        $phpFile = $this->path($this->job->file);
        $agents = is_file("{$this->app->path}/AGENTS.md") ? "{$appPath}/AGENTS.md" : null;

        $handle = $go ? '`Handle(ctx)`' : 'its `handle(self)` method';
        $failed = $go
            ? 'a `Failed(ctx context.Context, err error) error` method on the struct; Laravel Go calls it when the job fails for good'
            : 'an `async fn failed(self, error: &laravel::Error)` method in the same `#[job]` impl; Laravel Rust calls it when the job fails for good';
        $stubParts = $go
            ? "the `{$class}` struct, its `JobName()`, and a `Handle` that returns a \"not ported yet\" error"
            : "the `{$class}` struct, its `#[job(name = \"{$this->job->name}\")]` impl, and a `handle` that returns a \"not ported yet\" error";
        $wire = $go
            ? "the struct's fields, their `json` tags, or `JobName()`"
            : 'the struct\'s fields or the `#[job(name = …)]` attribute';
        $registration = $this->registered
            ? ($go ? "- `{$registry}`: `{$class}{}` added to `jobs.All`." : "- `{$registry}`: `pub mod ".basename($jobFile, '.rs').';` added.')
            : "- **Not done:** register the job yourself in `{$registry}`".($go ? ' (add it to `jobs.All`).' : '.');
        $maps = $go ? 'Go maps don\'t' : 'Rust `HashMap`s don\'t';

        $steps = [];

        if ($agents !== null) {
            $steps[] = "**Read `{$agents}` first** and follow it. Use the framework docs and skills it points to instead of guessing APIs from Laravel PHP.";
        }

        $steps[] = $this->job->handles
            ? "**Port `handle()` into {$handle}**, with the PHP classes it uses (all below). Work from the PHP code in this prompt. Put supporting code where the {$lang} app's conventions say, such as a module for the domain."
            : "**The PHP job has no `handle()` method,** so there's no logic below to port. Stop and ask the user what the job should do.";

        if ($this->job->fails) {
            $steps[] = "**Port `failed()`** into {$failed}.";
        }

        if ($this->job->tables !== []) {
            $steps[] = '**Use the same database,** as described under Database.';
        }

        $steps[] = '**Verify:** `'.implode('` and `', $this->app->checks())."` pass in `{$appPath}`. If the job has pure logic, such as a calculation, add a focused test for it. Take its expected values from running the PHP code (for example with `php artisan tinker`), not from reasoning about what the code should return.";

        if ($this->fixture !== null) {
            $steps[] = "**Test the payload:** `{$this->path($this->fixture)}` is a reviewed sample of what PHP sends. Add a {$lang} test that reads that file, decodes its `data` into the job, and checks each field's value. Don't copy the JSON into the test: read the file, so the test notices when PHP's payload changes.";
        }

        if ($this->parity !== null) {
            $parityTest = $this->path($this->parity->path());
            $phpApp = $this->path(dirname($this->parity->configPath()));
            $steps[] = "**Complete the parity test** `{$parityTest}`, which `rosetta:port` wrote. It runs the PHP `handle()` and the {$lang} port and compares what they write. Fill in its TODOs: committed test data with at least one case whose right answer you know, test databases for every connection (ask the user which to use if you can't tell), and the comparison. Run it in `{$phpApp}` with `vendor/bin/phpunit -c phpunit.parity.xml` until it passes. Fix differences in the {$lang} code; don't hide them by ignoring columns.";
        }

        if ($this->job->handles) {
            $steps[] = "**Keep the PHP job's `handle()`".($this->job->fails ? ' and `failed()`' : '')."** in `{$phpFile}`: they're the reference implementation. Parity tests compare against them, and `Rosetta::handleHere()` can run them as a fallback during the rollout. The user removes them once the port is trusted.";
        }

        $steps[] = '**Finish with a short summary:** the files you created or changed, and anything you weren\'t sure about.';

        $numbered = implode("\n", array_map(fn (int $i, string $step) => ($i + 1).". {$step}", array_keys($steps), $steps));

        return <<<MD
        # Port the `{$this->job->name}` job from PHP to {$lang}

        A Laravel PHP app dispatches `{$this->job->class}`. From now on, a Laravel {$lang} app runs it instead. The PHP app keeps dispatching the job exactly as before: Rosetta stores it on the queue as plain JSON, and the {$lang} app's own `queue:work` runs it.

        **Your task:** write the {$lang} code that does what the PHP job's `handle()` does.

        {$this->pathsNote()}

        ## The job

        - **PHP class:** `{$this->job->class}`, in `{$phpFile}`.
        - **Name on the queue:** `{$this->job->name}`.
        - **Queue:** `{$this->job->queue}`. {$this->workerNote($appPath)}
        - **What the {$lang} worker receives:**

        ```json
        {$this->job->examplePayload()}
        ```

        ## Already done

        `php artisan rosetta:port` set up the {$lang} side of the job:

        - `{$jobFile}`: {$stubParts}.
        {$registration}

        **Don't change {$wire}.** They match the PHP class, and they're how the two apps agree on the job.{$this->defaultsNote()}{$this->policyNote()}

        ## What to do

        {$numbered}

        ## Port it faithfully

        The {$lang} version must produce the same results as the PHP version, and they'll be compared.

        - **Same steps, same order:** the same reads, writes and status updates, with the same values.
        - **Same algorithm:** port it as written. Don't add concurrency, caching or shortcuts, and don't change thresholds or limits. The speed-up should come from {$lang} alone.
        - **PHP behaviors that differ in {$lang}:**
          - `intdiv()` truncates, integers overflow into floats, and `round()` rounds half away from zero.
          - `strlen()`, `substr()` and `\$s[\$i]` work on bytes; the `mb_*` functions work on characters. Reading `\$s[\$i]` past the end of a string, such as `\$name[0]` on an empty string, throws in Laravel, so the job fails: fail in the same cases.
          - PHP arrays keep insertion order; {$maps}.
          - `sort()` isn't stable, and `==` compares loosely.
          - `crc32()` returns an unsigned 32-bit value.
          - `now()` and dates use the app's timezone, `{$this->timezone}`. Laravel PHP writes dates to the database in whole seconds (`Y-m-d H:i:s`): drop the fraction before writing, or the stored times won't match.
          - Floats PHP writes to the database are converted to text with 14 significant digits (PHP's `precision` setting): PHP stores `0.94738095238095` where {$lang} would store `0.9473809523809523`. Round to 14 significant digits before writing if the stored values must match PHP's exactly.{$this->fmaNote()}
        {$this->database()}
        ## The PHP code

        Everything the job uses from the PHP app{$this->truncatedNote()}:

        {$this->code()}
        MD;
    }

    private function workerNote(string $appPath): string
    {
        $lang = $this->app->label();
        $queue = $this->job->queue;
        $worker = $this->app->workerQueue($this->job);

        if ($worker === null) {
            return "Check that the {$lang} app's worker uses the same queue connection as PHP and reads the `{$queue}` queue.";
        }

        $key = $worker['key'];
        $connection = $this->app->env('QUEUE_CONNECTION');
        $expected = $worker['connection'];
        $mismatch = "Point out the mismatch in your summary; don't change it yourself.";

        if ($connection !== null && $connection !== $expected) {
            return "**The {$lang} app uses `QUEUE_CONNECTION={$connection}`.** The job needs `QUEUE_CONNECTION={$expected}` and `{$key}={$queue}` in `{$appPath}/.env`. {$mismatch}";
        }

        if ($worker['queue'] !== null && $worker['queue'] !== $queue) {
            return "**The {$lang} app's worker reads `{$worker['queue']}`, not `{$queue}`** (`{$key}` in `{$appPath}/.env`). {$mismatch}";
        }

        if ($worker['queue'] === null || $connection === null) {
            return "Check that the {$lang} app's worker reads the `{$queue}` queue (`{$key}` in `{$appPath}/.env`, with `QUEUE_CONNECTION={$expected}`).";
        }

        return "The {$lang} app's worker reads it (`{$key}={$queue}` in `{$appPath}/.env`).";
    }

    private function database(): string
    {
        if ($this->job->tables === []) {
            return '';
        }

        $lang = $this->app->label();
        $connections = [];

        foreach ($this->job->connections as $name => $config) {
            $where = isset($config['database']) ? "database `{$config['database']}`" : 'its database';
            $host = isset($config['host']) ? ' on '.$config['host'].(isset($config['port']) ? ":{$config['port']}" : '') : '';
            $user = isset($config['username']) ? ", user `{$config['username']}`" : '';
            $connections[$name] = ($config['driver'] ?? 'unknown driver').", {$where}{$host}{$user}";
        }

        $intro = count($connections) === 1
            ? 'The job uses the PHP app\'s `'.array_key_first($connections).'` connection: '.current($connections).'.'
            : 'The job uses these PHP app connections: '.implode('; ', array_map(fn (string $name, string $details) => "`{$name}` ({$details})", array_keys($connections), $connections)).'.';

        $tables = '';

        foreach ($this->job->tables as $table => $info) {
            $tables .= "\n### `{$table}`".(count($this->job->connections) > 1 ? " ({$info['connection']})" : '')."\n\n";

            if ($info['columns'] === []) {
                $tables .= "The schema wasn't readable from the PHP app; check the migrations.\n";

                continue;
            }

            $tables .= "| Column | Type | Nullable |\n|---|---|---|\n";

            foreach ($info['columns'] as $column) {
                $tables .= "| `{$column['name']}` | {$column['type']} | ".($column['nullable'] ? 'yes' : 'no')." |\n";
            }
        }

        return "\n## Database\n\n{$intro} The {$lang} app needs a connection to the same database, with the same name: check its configuration, and add one if it's missing. Don't create or change tables; the PHP app owns them.\n{$tables}";
    }

    private function code(): string
    {
        $blocks = [];

        foreach ($this->job->sources as $file) {
            $code = rtrim((string) file_get_contents($file));
            $blocks[] = "### `{$this->path($file)}`\n\n```php\n{$code}\n```";
        }

        return implode("\n\n", $blocks)."\n";
    }

    private function defaultsNote(): string
    {
        foreach ($this->job->fields as $field) {
            if ($field['optional'] && $field['default'] !== null) {
                $where = $this->app->language === 'go' ? 'its `UnmarshalJSON`' : 'the `#[serde(default = …)]` functions';

                return "\n\nThe job has optional parameters with defaults. A payload from an older or hand-written producer may leave them out, and PHP then uses the defaults, so {$where} fills them in the same way. Keep that.";
            }
        }

        return '';
    }

    private function fmaNote(): string
    {
        return $this->app->language === 'go'
            ? "\n  - On arm64, Go may fuse `a*b + c` into one multiply-add, which rounds differently from PHP. Write `float64(a*b) + c` where float results must match exactly."
            : '';
    }

    private function policyNote(): string
    {
        if ($this->job->policy === []) {
            return '';
        }

        $properties = implode(', ', array_map(fn (string $name) => '`'.$name.'`', $this->job->policyNames()));
        $where = $this->app->language === 'go' ? '`JobOptions()`' : 'the `#[job(...)]` attribute';

        return "\n\nThe PHP job's retry policy ({$properties}) is already in {$where}: Laravel {$this->app->label()} reads it from there, not from the payload. Keep it.";
    }

    private function pathsNote(): string
    {
        return $this->root === DIRECTORY_SEPARATOR ? 'Paths are absolute.' : "Paths are relative to `{$this->root}`.";
    }

    private function truncatedNote(): string
    {
        return $this->job->truncated ? ' (cut short: read the classes it references yourself)' : '';
    }

    private function path(string $path): string
    {
        if ($this->root === DIRECTORY_SEPARATOR) {
            return $path;
        }

        $path = (string) (realpath($path) ?: $path);
        $root = rtrim((string) (realpath($this->root) ?: $this->root), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }
}
