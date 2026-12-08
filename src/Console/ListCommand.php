<?php

namespace Rosetta\Console;

use Illuminate\Console\Command;
use Rosetta\JobDefinition;
use Rosetta\Registry;

class ListCommand extends Command
{
    protected $signature = 'rosetta:list';

    protected $description = 'List the portable jobs this application knows, who consumes them, and where they go';

    public function handle(Registry $registry): int
    {
        $jobs = $registry->all();

        if ($jobs === []) {
            $this->components->warn('No portable jobs are registered. Run `php artisan rosetta:generate`.');

            return self::SUCCESS;
        }

        ksort($jobs);

        $this->table(
            ['Job', 'Consumer', 'Queue', 'Handled here by', 'Tries', 'Backoff', 'Timeout'],
            array_map(fn (JobDefinition $job) => [
                $job->name,
                $job->consumer ?? '-',
                $job->queue ?? '(connection default)',
                $job->handledHere ? $job->handler : '-',
                $job->tries ?? '-',
                $job->backoff === [] ? '-' : implode(', ', $job->backoff).'s',
                $job->timeout === null ? '-' : $job->timeout.'s',
            ], array_values($jobs)),
        );

        return self::SUCCESS;
    }
}
