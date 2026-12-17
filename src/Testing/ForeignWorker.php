<?php

namespace Rosetta\Testing;

use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Rosetta\Contracts\PortableJob;
use Rosetta\Queue\RosettaQueue;
use Rosetta\Rosetta;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs a portable job in a real Laravel Go or Laravel Rust worker, from a
 * PHP test: the app dispatches the job as usual, and the foreign app's own
 * `queue:work` runs it.
 *
 *   $run = ForeignWorker::go(base_path('../go'))
 *       ->usingBinary(env('ROSETTA_WORKER_GO'))      // a prebuilt worker, in CI
 *       ->environment(['CRM_DATABASE_URL' => 'postgres://postgres@127.0.0.1/crm_test'])
 *       ->sharing('crm')
 *       ->run(new FindDuplicateContacts($runId));
 *
 *   $run->assertSucceeded();
 *
 * For each run, it:
 *  1. checks the test is safe to run (APP_ENV=testing, no fake, no open
 *     transaction on the databases the worker shares);
 *  2. dispatches the job to a queue of its own, on the app's portable Redis
 *     connection;
 *  3. runs the worker once on that queue (`queue:work redis --queue=…
 *     --stop-when-empty`), from an empty directory, with only the environment
 *     you give it plus the Redis settings, so it reads no .env file;
 *  4. reads the outcome from the worker's output (it exits 0 even when the
 *     job fails), counts what's left on the queue, and deletes the queue.
 *
 * The worker is another process with its own database connections: it can't
 * see rows a test wrote inside a transaction (RefreshDatabase,
 * DatabaseTransactions). Commit them, and use test databases only.
 */
final class ForeignWorker
{
    /** Variables the worker inherits from the PHP process; everything else is unset. */
    private const INHERITED = ['PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'TMPDIR', 'TMP', 'TEMP', 'LANG', 'TZ', 'SYSTEMROOT', 'GOPATH', 'GOCACHE', 'GOMODCACHE', 'GOFLAGS', 'GOTOOLCHAIN', 'CARGO_HOME', 'RUSTUP_HOME', 'CARGO_TARGET_DIR'];

    /** Outcomes Laravel Go and Laravel Rust print after a job's name. */
    private const OUTCOMES = ['succeeded', 'released', 'deleted', 'debounced', 'missing models', 'retrying', 'failed'];

    /** @var array<string, string> binaries built in this PHP process, by app path */
    private static array $built = [];

    private ?string $binary = null;

    /** @var array<string, string> */
    private array $environment = [];

    /** @var list<string> */
    private array $shared = [];

    private ?string $connection = null;

    private int $timeout = 120;

    private bool $inAppDirectory = false;

    /**
     * @param  'go'|'rust'|null  $language  how to build $app; null for a given executable
     */
    private function __construct(
        private readonly string $label,
        private readonly ?string $app,
        private readonly ?string $language,
    ) {}

    /**
     * A Laravel Go app's worker, built with `go build` the first time a test
     * needs it, unless usingBinary() gives a prebuilt one.
     */
    public static function go(string $app): self
    {
        return new self('go', self::directory($app), 'go');
    }

    /**
     * A Laravel Rust app's worker, built with `cargo build --release` the
     * first time a test needs it, unless usingBinary() gives a prebuilt one.
     */
    public static function rust(string $app): self
    {
        return new self('rust', self::directory($app), 'rust');
    }

    /**
     * Any prebuilt Laravel Go or Laravel Rust app binary.
     */
    public static function executable(string $path, string $label = 'worker'): self
    {
        return (new self($label, null, null))->usingBinary($path);
    }

    /**
     * Run this prebuilt binary instead of building the app. A null path is
     * ignored, so `->usingBinary(env('ROSETTA_WORKER_GO'))` builds locally and
     * uses CI's binary when the variable is set.
     */
    public function usingBinary(?string $path): self
    {
        if ($path === null || $path === '') {
            return $this;
        }

        if (! is_file($path) || ! is_executable($path)) {
            throw new RuntimeException("The worker binary {$path} doesn't exist or isn't executable.");
        }

        $this->binary = (string) realpath($path);

        return $this;
    }

    /**
     * Environment variables for the worker: the databases and services the
     * job uses, as the foreign app names them. They override the Redis
     * settings Rosetta passes, and APP_ENV, APP_KEY and CACHE_STORE.
     *
     * @param  array<string, string|int|float|bool>  $variables
     */
    public function environment(array $variables): self
    {
        foreach ($variables as $name => $value) {
            $this->environment[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $this;
    }

    /**
     * The PHP app's database connections the worker also uses. Before each
     * run, Rosetta checks none of them has an open transaction, whose rows the
     * worker couldn't see.
     */
    public function sharing(string ...$connections): self
    {
        $this->shared = [...$this->shared, ...$connections];

        return $this;
    }

    /**
     * The PHP queue connection to dispatch on. Defaults to Rosetta's
     * connection; it must use the rosetta-redis driver.
     */
    public function connection(string $name): self
    {
        $this->connection = $name;

        return $this;
    }

    /**
     * Seconds the worker may run before the test stops it and fails. Keep it
     * above the job's own timeout.
     */
    public function timeout(int $seconds): self
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Run the worker from the app's directory instead of an empty one, so it
     * reads the app's .env file. Variables from environment() still win.
     */
    public function inAppDirectory(): self
    {
        if ($this->app === null) {
            throw new LogicException('inAppDirectory() needs an app: use ForeignWorker::go() or ForeignWorker::rust().');
        }

        $this->inAppDirectory = true;

        return $this;
    }

    /**
     * The worker binary: the prebuilt one, or the app built once per PHP
     * process. Go builds incrementally, so this takes about a second once
     * its build cache is warm; a cold Rust release build takes minutes.
     */
    public function build(): string
    {
        if ($this->binary !== null) {
            return $this->binary;
        }

        if (isset(self::$built[$this->app])) {
            return self::$built[$this->app];
        }

        if ($this->language === 'go') {
            $binary = sys_get_temp_dir().'/rosetta-worker-'.md5((string) $this->app);
            $command = ['go', 'build', '-o', $binary, '.'];
        } else {
            preg_match('/^\[package\][^\[]*?^name\s*=\s*"([^"]+)"/ms', (string) file_get_contents("{$this->app}/Cargo.toml"), $match);
            $binary = "{$this->app}/target/release/".($match[1] ?? throw new RuntimeException("Couldn't find the package name in {$this->app}/Cargo.toml."));
            $command = ['cargo', 'build', '--release', '--quiet'];
        }

        $process = new Process($command, $this->app, timeout: 1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("Building the {$this->label} worker failed (".implode(' ', $command)."):\n".$process->getErrorOutput().$process->getOutput());
        }

        return self::$built[(string) $this->app] = $binary;
    }

    /**
     * Dispatch the job from PHP and run the worker until its queue is empty.
     */
    public function run(PortableJob $job): JobRun
    {
        $connection = $this->checkSafeToRun();
        $binary = $this->build();
        $queue = 'rosetta-test-'.Str::lower(Str::random(16));
        $directory = $this->inAppDirectory ? (string) $this->app : self::emptyDirectory();
        $process = new Process(
            [$binary, 'queue:work', 'redis', "--queue={$queue}", '--stop-when-empty'],
            $directory,
            $this->workerEnvironment($connection, $queue),
            timeout: $this->timeout,
        );

        try {
            $id = app(Rosetta::class)->push($job, connection: $connection, queue: $queue);

            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                throw new RuntimeException("The {$this->label} worker didn't finish within {$this->timeout} seconds, so the test stopped it. Raise timeout() if the job needs longer.\n\nWorker output:\n".self::clean($process->getOutput().$process->getErrorOutput()));
            }

            $output = self::clean($process->getOutput().$process->getErrorOutput());

            return new JobRun(
                runner: $this->label,
                job: $job::jobName(),
                id: $id,
                attempts: self::attempts($job::jobName(), $output),
                exitCode: (int) $process->getExitCode(),
                output: $output,
                remaining: (int) $this->queue($connection)->size($queue),
            );
        } finally {
            if ($process->isRunning()) {
                $process->stop(5);
            }

            $this->queue($connection)->clear($queue);

            if (! $this->inAppDirectory) {
                self::delete($directory);
            }
        }
    }

    /**
     * The checks that keep a test from reaching data it shouldn't, or from
     * passing for the wrong reason. Returns the queue connection to use.
     */
    private function checkSafeToRun(): string
    {
        if (! app()->environment('testing')) {
            throw new LogicException('ForeignWorker runs a real worker against real services, so it only runs when APP_ENV is "testing".');
        }

        if (app(Rosetta::class) instanceof RosettaFake) {
            throw new LogicException('Rosetta::fake() is active, so the job would never reach the worker. Use the fake or ForeignWorker in a test, not both.');
        }

        $connection = $this->connection ?? (string) config('rosetta.connection', 'rosetta');

        if (config("queue.connections.{$connection}.driver") !== 'rosetta-redis') {
            throw new LogicException("ForeignWorker dispatches over Redis, but the [{$connection}] queue connection doesn't use the rosetta-redis driver.");
        }

        foreach ($this->shared as $name) {
            $database = DB::connection($name);

            if ($database->transactionLevel() > 0) {
                throw new LogicException("The [{$name}] database connection has an open transaction, so the worker, another process, couldn't see its rows. Don't use RefreshDatabase or DatabaseTransactions for it: commit the test's rows, and clean them up yourself.");
            }

            if ($database->getDriverName() === 'sqlite' && $database->getConfig('database') === ':memory:') {
                throw new LogicException("The [{$name}] database connection is an in-memory SQLite database, which only this PHP process can see.");
            }
        }

        return $connection;
    }

    /**
     * @return array<string, string|false>
     */
    private function workerEnvironment(string $connection, string $queue): array
    {
        $redis = (array) config('database.redis.'.config("queue.connections.{$connection}.connection", 'default'), []);

        $defaults = [
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            // The worker checks the cache for restart signals; keep that in memory.
            'CACHE_STORE' => 'memory',
            'QUEUE_CONNECTION' => 'redis',
            'REDIS_URL' => self::redisUrl($redis),
            'REDIS_DB' => (string) ($redis['database'] ?? 0),
            // Jobs the job dispatches without a queue land here too.
            'REDIS_QUEUE' => $queue,
        ];

        $unset = [];

        foreach ([getenv(), $_ENV, $_SERVER] as $variables) {
            foreach ($variables as $name => $value) {
                if (is_string($name) && ! in_array($name, self::INHERITED, true) && ! str_starts_with($name, 'LC_')) {
                    $unset[$name] = false;
                }
            }
        }

        return $this->environment + $defaults + $unset;
    }

    private function queue(string $connection): RosettaQueue
    {
        return app(Rosetta::class)->connection($connection);
    }

    /**
     * @param  array<string, mixed>  $redis
     */
    private static function redisUrl(array $redis): string
    {
        if (! empty($redis['url'])) {
            return (string) preg_replace('~/\d+$~', '', (string) $redis['url']);
        }

        $scheme = in_array($redis['scheme'] ?? null, ['tls', 'rediss'], true) ? 'rediss' : 'redis';
        $username = isset($redis['username']) && $redis['username'] !== '' ? rawurlencode((string) $redis['username']) : '';
        $password = isset($redis['password']) && $redis['password'] !== '' && $redis['password'] !== 'null' ? rawurlencode((string) $redis['password']) : '';
        $credentials = $password !== '' ? "{$username}:{$password}@" : ($username !== '' ? "{$username}@" : '');

        return "{$scheme}://{$credentials}".($redis['host'] ?? '127.0.0.1').':'.($redis['port'] ?? 6379);
    }

    /**
     * Each attempt the worker reported for the job: Laravel Go and Laravel
     * Rust print "<name>[ <outcome>]  <duration>", optionally after a status
     * symbol, then the error on the next line.
     *
     * @return list<array{outcome: string, error: ?string}>
     */
    private static function attempts(string $name, string $output): array
    {
        // Go's terminal.Elapsed and Rust's elapsed omit a zero second unit
        // and only pair adjacent units: 1m 5s, 2h 15m, or 4d 6h.
        $minutesOrSeconds = '(?:[1-9]|[1-5][0-9])';
        $hours = '(?:[1-9]|1[0-9]|2[0-3])';
        $duration = '(?:[0-9]+\.[0-9]ms|[0-9]+\.[0-9]{2}s'
            ."|{$minutesOrSeconds}m(?: {$minutesOrSeconds}s)?"
            ."|{$hours}h(?: {$minutesOrSeconds}m)?"
            ."|[1-9][0-9]*d(?: {$hours}h)?)";
        $pattern = '/^(?:[◆▲■●] )?'.preg_quote($name, '/').'(?: ('.implode('|', self::OUTCOMES).'))?  '.$duration.'$/u';

        $lines = explode("\n", $output);
        $attempts = [];

        foreach ($lines as $i => $line) {
            if (preg_match($pattern, rtrim($line), $match)) {
                $outcome = ($match[1] ?? '') ?: 'succeeded';
                $next = trim($lines[$i + 1] ?? '');
                $error = $outcome !== 'succeeded' && $next !== '' && ! preg_match($pattern, $next) ? $next : null;

                $attempts[] = ['outcome' => $outcome, 'error' => $error];
            }
        }

        return $attempts;
    }

    private static function clean(string $output): string
    {
        return trim((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output));
    }

    private static function directory(string $app): string
    {
        $path = realpath($app);

        if ($path === false || ! is_dir($path)) {
            throw new RuntimeException("The app directory {$app} doesn't exist.");
        }

        return $path;
    }

    private static function emptyDirectory(): string
    {
        $directory = sys_get_temp_dir().'/rosetta-worker-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);

        return $directory;
    }

    private static function delete(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($files as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($directory);
    }
}
