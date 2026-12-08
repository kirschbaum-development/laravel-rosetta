<?php

namespace Rosetta\Console;

use Illuminate\Console\Command;
use Rosetta\Codegen\CodeGenerator;
use Rosetta\Codegen\Exceptions\ContractException;
use Rosetta\Codegen\RosettaConfig;

class GenerateCommand extends Command
{
    protected $signature = 'rosetta:generate
        {--config= : Path to rosetta.json (defaults to the nearest one above this app)}
        {--check : Fail if generated code is missing or out of date, without writing}';

    protected $description = 'Generate portable job types for every app in the monorepo from the contracts';

    public function handle(): int
    {
        $file = $this->option('config') ?: config('rosetta.config_file') ?: RosettaConfig::find($this->laravel->basePath());

        if (! $file) {
            $this->components->error('No rosetta.json found in this app or any parent directory. Pass --config=path/to/rosetta.json.');

            return self::FAILURE;
        }

        try {
            $generator = CodeGenerator::fromFile($file);

            return $this->option('check') ? $this->check($generator) : $this->write($generator);
        } catch (ContractException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
    }

    protected function write(CodeGenerator $generator): int
    {
        $report = $generator->write();

        foreach (['written' => 'Generated', 'scaffolded' => 'Created handler stub', 'deleted' => 'Deleted stale'] as $key => $label) {
            foreach ($report[$key] as $path) {
                $this->components->twoColumnDetail($label, $path);
            }
        }

        $this->components->info(sprintf(
            '%d generated, %d unchanged, %d handler stubs created, %d stale removed.',
            count($report['written']), count($report['unchanged']), count($report['scaffolded']), count($report['deleted']),
        ));

        return self::SUCCESS;
    }

    protected function check(CodeGenerator $generator): int
    {
        $problems = $generator->check();

        if ($problems === []) {
            $this->components->info('Generated code is up to date with the contracts.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        $this->components->warn('Run `php artisan rosetta:generate` and commit the result.');

        return self::FAILURE;
    }
}
