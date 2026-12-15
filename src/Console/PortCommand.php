<?php

namespace Rosetta\Console;

use Closure;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Laravel\AgentDetector\AgentDetector;
use Rosetta\Contracts\PortableJob;
use Rosetta\Porting\JobSource;
use Rosetta\Porting\ParityTest;
use Rosetta\Porting\PortPrompt;
use Rosetta\Porting\TargetApp;

class PortCommand extends Command
{
    protected $signature = 'rosetta:port
        {job : The portable job class, such as FindDuplicateContacts or App\\Jobs\\FindDuplicateContacts}
        {app : The path to the Laravel Go or Laravel Rust app that will run it, such as ../go}
        {--force : Overwrite the job\'s file in that app if it already exists}
        {--parity-test : Also write a PHPUnit test comparing the PHP and the ported job, for the port to complete}';

    protected $description = 'Start moving a portable job to a Laravel Go or Rust app: write its struct there, and a prompt for your coding agent to port the logic';

    /**
     * Replaces agent detection, in tests: returns the agent's name, or null
     * for a person at a terminal.
     *
     * @var (Closure(): ?string)|null
     */
    public static ?Closure $detectAgentUsing = null;

    public function handle(): int
    {
        $class = $this->resolveClass((string) $this->argument('job'));

        if ($class === null) {
            $this->components->error("There's no job class [{$this->argument('job')}].");

            return self::FAILURE;
        }

        if (! is_subclass_of($class, PortableJob::class)) {
            $this->components->error("{$class} isn't a portable job yet. Implement PortableJob first:");
            $this->line(<<<'PHP'
                  class FindDuplicateContacts implements PortableJob
                  {
                      use Portable;

                      public const QUEUE = 'go';   // optional: the queue the Go or Rust worker reads
                PHP);

            return self::FAILURE;
        }

        try {
            $app = TargetApp::at($this->resolvePath((string) $this->argument('app')));
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $job = JobSource::read($class, $this->laravel->path());

        if (! $this->canPortPolicy($job, $app)) {
            return self::FAILURE;
        }

        $root = $this->root($this->laravel->basePath(), $app->path);
        $relative = function (string $path) use ($root): string {
            $path = (string) (realpath($path) ?: $path);

            return $root !== '/' && str_starts_with($path, $root.'/') ? substr($path, strlen($root) + 1) : $path;
        };

        $this->newLine();
        $this->components->twoColumnDetail('<fg=gray>Job</>', "{$job->name}, on the \"".($job->queue ?? 'default')."\" queue, to the {$app->label()} app");

        $jobFile = $app->jobFile($job);

        if (is_file($jobFile) && ! $this->option('force')) {
            $this->components->twoColumnDetail('<fg=gray>Kept</>', $relative($jobFile).' <fg=gray>(exists; --force overwrites it)</>');
        } else {
            $app->writeStub($job);
            $this->components->twoColumnDetail('<fg=gray>Wrote</>', $relative($jobFile).' <fg=gray>(struct, name, handler stub)</>');
        }

        $registered = $app->register($job);
        $this->components->twoColumnDetail('<fg=gray>Registered</>', $registered ? $relative($app->registryFile()) : '<fg=yellow>not done: register it yourself</>');

        $parity = null;

        if ($this->option('parity-test')) {
            $parity = new ParityTest($job, $app, $this->laravel->basePath());
            $wroteTest = $parity->writeTest();
            $wroteConfig = $parity->writeConfig();
            $this->components->twoColumnDetail('<fg=gray>Parity test</>', $relative($parity->path()).($wroteTest ? ' <fg=gray>(fill in its TODOs)</>' : ' <fg=gray>(kept: it exists)</>'));

            if ($wroteConfig) {
                $this->components->twoColumnDetail('<fg=gray>Wrote</>', $relative($parity->configPath()).' <fg=gray>(runs only the parity tests)</>');
            }
        }

        $fixture = $this->laravel->basePath("tests/rosetta/{$job->name}.json");
        $fixture = is_file($fixture) ? $fixture : null;

        $prompt = (new PortPrompt($job, $app, $root, $registered, (string) config('app.timezone', 'UTC'), $fixture, $parity))->render();
        $promptFile = $this->savePrompt($job, $app, $prompt);
        $this->components->twoColumnDetail('<fg=gray>Prompt</>', $relative($promptFile).' <fg=gray>('.count($job->sources).' PHP files, '.count($job->tables).' tables)</>');

        $this->warnings($job, $app);

        if ($parity?->defaultSuiteIncludesParity()) {
            $this->components->warn('phpunit.xml runs every test under tests/, so `php artisan test` would also run the parity test, which needs the worker and test databases. List tests/Unit and tests/Feature there instead.');
        }
        $this->newLine();

        if (($agent = $this->agent()) !== null) {
            // The agent that ran the command carries on with the port. It reads
            // the prompt from the file: console output can be cut short or
            // reformatted for agents (laravel/pao), and the prompt is code.
            $this->line("  <options=bold>Next, for {$agent}:</> read {$promptFile} and carry out the port it describes. It's the rest of this task: porting the job's logic to {$app->label()}.");
            $this->newLine();

            return self::SUCCESS;
        }

        $this->line("  <options=bold>Next:</> give the prompt to your coding agent, from <fg=gray>{$root}</>:");
        $this->newLine();
        $this->line('    claude "$(cat '.$relative($promptFile).')"');
        $this->newLine();

        return self::SUCCESS;
    }

    private function canPortPolicy(JobSource $job, TargetApp $app): bool
    {
        $go = $app->language === 'go';
        $reasons = [
            'tries' => 'PHP allows unlimited attempts, but '.($go ? 'Go allows one attempt' : 'Rust requires at least one attempt'),
            'timeout' => 'PHP disables the timeout, but '.($go ? 'Go uses its default timeout' : 'Rust sets a zero-duration timeout'),
            'maxExceptions' => 'PHP fails on the first exception, but '.($go ? 'Go disables the exception limit' : 'Rust requires at least one max error'),
        ];

        if (! $go) {
            $reasons['retryFor'] = 'PHP disables the retry window, but Rust treats it as already expired';
        }

        $valid = true;
        $names = $job->policyNames();
        foreach (array_keys($job->policy) as $index => $key) {
            if ($job->policy[$key] === 0 && isset($reasons[$key])) {
                $this->components->error("Cannot port {$job->shortName()}: {$names[$index]} = 0. {$reasons[$key]}.");
                $valid = false;
            }
        }

        if (! $valid) {
            $this->line('Set a positive value in PHP before porting or keep this job on PHP.');
        }

        return $valid;
    }

    /**
     * The coding agent running this command, if any, from the environment
     * variables agents set (CLAUDECODE, AI_AGENT, CURSOR_AGENT…).
     */
    private function agent(): ?string
    {
        if (static::$detectAgentUsing !== null) {
            return (static::$detectAgentUsing)();
        }

        $result = AgentDetector::detect();

        return $result->isAgent ? ($result->knownAgent()?->label() ?? $result->name) : null;
    }

    /**
     * @return class-string|null
     */
    private function resolveClass(string $name): ?string
    {
        $name = ltrim($name, '\\');

        if (class_exists($name)) {
            return $name;
        }

        try {
            $candidate = $this->laravel->getNamespace().'Jobs\\'.$name;
        } catch (\RuntimeException) {
            return null;
        }

        return class_exists($candidate) ? $candidate : null;
    }

    private function resolvePath(string $path): string
    {
        if (($real = realpath($path)) !== false) {
            return $real;
        }

        return realpath($this->laravel->basePath($path)) ?: $path;
    }

    /**
     * Where to run the agent from: the repository holding both apps, or else
     * the deepest directory holding both.
     */
    private function root(string $a, string $b): string
    {
        $a = (string) (realpath($a) ?: $a);
        $b = (string) (realpath($b) ?: $b);

        for ($dir = $a; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (file_exists("{$dir}/.git")) {
                if (str_starts_with($b.'/', $dir.'/')) {
                    return $dir;
                }

                break;
            }
        }

        return $this->commonRoot($a, $b);
    }

    private function commonRoot(string $a, string $b): string
    {
        $a = explode('/', rtrim((string) (realpath($a) ?: $a), '/'));
        $b = explode('/', rtrim((string) (realpath($b) ?: $b), '/'));
        $common = [];

        foreach ($a as $i => $part) {
            if (($b[$i] ?? null) !== $part) {
                break;
            }

            $common[] = $part;
        }

        return implode('/', $common) ?: '/';
    }

    private function savePrompt(JobSource $job, TargetApp $app, string $prompt): string
    {
        $directory = $this->laravel->storagePath('rosetta');

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
            file_put_contents("{$directory}/.gitignore", "*\n!.gitignore\n");
        }

        $file = "{$directory}/port-{$job->name}-{$app->language}.md";
        file_put_contents($file, $prompt);

        return $file;
    }

    private function warnings(JobSource $job, TargetApp $app): void
    {
        $queue = $job->queue ?? 'default';
        $workerQueue = $app->workerQueue();

        if (! $job->handles) {
            $this->components->warn("{$job->shortName()} has no handle() method, so the prompt has no PHP logic to port.");
        }

        if ($workerQueue !== null && $workerQueue !== $queue) {
            $this->components->warn("The {$app->label()} worker reads the \"{$workerQueue}\" queue (REDIS_QUEUE), but the job goes to \"{$queue}\".");
        }

        // The rest only applies when this app's portable jobs go through Redis.
        $connection = config('queue.connections.rosetta');

        if (($connection['driver'] ?? null) !== 'rosetta-redis' || ! $app->hasEnv()) {
            return;
        }

        $queueConnection = $app->env('QUEUE_CONNECTION');

        if ($queueConnection !== null && $queueConnection !== 'redis') {
            $this->components->warn("The {$app->label()} app's QUEUE_CONNECTION is \"{$queueConnection}\": set it to \"redis\" so its worker reads the jobs this app sends.");
        }

        $here = (string) (config('database.redis.'.($connection['connection'] ?? 'rosetta').'.database') ?? '0');
        $there = $app->env('REDIS_DB') ?? '0';

        if ($here !== $there) {
            $this->components->warn("The {$app->label()} app uses Redis database {$there} (REDIS_DB), but this app sends jobs to database {$here}. Use the same one in both.");
        }

        if ($job->truncated) {
            $this->components->warn('The job uses a lot of code: the prompt includes the first files only.');
        }
    }
}
