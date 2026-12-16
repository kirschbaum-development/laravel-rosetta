<?php

namespace Rosetta\Console;

use Illuminate\Console\Command;
use ReflectionClass;
use Rosetta\Contracts\PortableJob;
use Rosetta\JobDefinition;
use Rosetta\Registry;
use Symfony\Component\Finder\Finder;
use Throwable;

class ListCommand extends Command
{
    protected $signature = 'rosetta:list';

    protected $description = 'List the portable jobs this application knows, who consumes them, and where they go';

    public function handle(Registry $registry): int
    {
        $jobs = $registry->all();

        // Jobs made portable by hand (with the Portable trait) aren't in a
        // manifest: find them in the app's code.
        foreach ($this->portableClasses() as $class) {
            $definition = JobDefinition::fromClass($class);
            $jobs[$definition->name] ??= $definition;
        }

        if ($jobs === []) {
            $this->components->warn('No portable jobs yet. Make a job portable (implements PortableJob, use Portable), or generate jobs from contracts with `php artisan rosetta:generate`.');

            return self::SUCCESS;
        }

        ksort($jobs);

        $this->table(
            ['Job', 'Class', 'Consumer', 'Queue', 'Handled here by', 'Tries', 'Backoff', 'Timeout'],
            array_map(fn (JobDefinition $job) => [
                $job->name,
                $job->class ?? '-',
                $job->consumer ?? '-',
                $job->queue ?? '(connection default)',
                $job->handledHere ? $job->handler : '-',
                $job->tries ?? '-',
                $job->backoff === [] ? '-' : implode(', ', $job->backoff).'s',
                $job->timeout === null ? '-' : $job->timeout.'s',
            ], array_values($jobs)),
        );

        foreach ($jobs as $job) {
            if (! $job->handledHere || $job->timeout === null) {
                continue;
            }

            $connection = $job->connection ?? config('rosetta.connection') ?? config('queue.default');
            $queue = config("queue.connections.{$connection}");

            if (! in_array($queue['driver'] ?? null, ['rosetta-redis', 'rosetta-database', 'rosetta-sqs'], true)) {
                continue;
            }

            $retryAfter = (int) ($queue['retry_after'] ?? 90);

            if ($job->timeout === 0) {
                $this->components->warn(
                    "{$job->name}: PHP timeout disabled, {$connection} retry_after {$retryAfter}s. "
                    .'Set a finite timeout shorter than the reservation or renew it while processing.'
                );
            } elseif ($job->timeout >= $retryAfter) {
                $this->components->warn(
                    "{$job->name}: timeout {$job->timeout}s, {$connection} retry_after {$retryAfter}s. "
                    .'Another worker may pick up the job while PHP is still running it. '
                    .'Set retry_after several seconds above the timeout (ROSETTA_RETRY_AFTER for default connections).'
                );
            }
        }

        return self::SUCCESS;
    }

    /**
     * The concrete PortableJob classes under app/.
     *
     * @return list<class-string<PortableJob>>
     */
    private function portableClasses(): array
    {
        if (! is_dir($this->laravel->path())) {
            return [];
        }

        $classes = [];

        foreach ((new Finder)->files()->in($this->laravel->path())->name('*.php')->contains('PortableJob') as $file) {
            $code = $file->getContents();

            if (! preg_match('/^namespace\s+([^;]+);/m', $code, $namespace)
                || ! preg_match('/^(?:(?:final|abstract|readonly)\s+)*class\s+(\w+)/m', $code, $name)) {
                continue;
            }

            $class = $namespace[1].'\\'.$name[1];

            try {
                if (is_subclass_of($class, PortableJob::class) && ! (new ReflectionClass($class))->isAbstract()) {
                    $classes[] = $class;
                }
            } catch (Throwable) {
                // A file that can't be loaded isn't a job we can list.
            }
        }

        return $classes;
    }
}
