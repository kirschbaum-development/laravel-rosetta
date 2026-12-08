<?php

namespace Rosetta\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

class TableCommand extends Command
{
    protected $signature = 'rosetta:table
        {--connection= : The database connection the portable queue uses}
        {--table=jobs : The table name (Go and Rust read DB_QUEUE_TABLE, default "jobs")}';

    protected $description = 'Create a migration for the portable queue table shared with Laravel Go and Laravel Rust';

    public function handle(Filesystem $files): int
    {
        $table = (string) $this->option('table');
        $connection = $this->option('connection');

        $stub = str_replace(
            ['{{ table }}', '{{ connection }}'],
            [$table, $connection === null ? 'null' : var_export($connection, true)],
            $files->get(__DIR__.'/../../database/migrations/create_portable_jobs_table.php.stub'),
        );

        $path = $this->laravel->databasePath('migrations/'.date('Y_m_d_His').'_create_portable_'.$table.'_table.php');
        $files->put($path, $stub);

        $this->components->info(sprintf('Migration [%s] created.', $path));

        return self::SUCCESS;
    }
}
