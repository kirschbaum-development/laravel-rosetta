<?php

namespace App\Crm;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DemoDatabase
{
    // Run before Artisan creates the migration repository or drops any tables.
    public static function beforeMigration(CommandStarting $event): void
    {
        if (! str_starts_with($event->command, 'migrate') && $event->command !== 'db:wipe') {
            return;
        }

        $name = $event->input->getParameterOption('--database', DB::getDefaultConnection());
        if ($event->command === 'migrate') {
            $path = $name === 'crm' ? 'database/migrations/2026_12_07_000001_create_crm_tables.php' : 'database/migrations/sqlite';
            if ((array) $event->input->getParameterOption('--path') !== [$path]) {
                throw new RuntimeException("Migrate the {$name} connection separately with --path={$path}.");
            }
        }

        $connection = DB::connection($name);

        if (app()->environment('testing') && $connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:') {
            return;
        }

        if ($name === 'sqlite') {
            if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== database_path('database.sqlite')) {
                throw new RuntimeException('Use only the demo SQLite file for framework migrations.');
            }
        } elseif ($name !== 'crm') {
            throw new RuntimeException('Only the demo SQLite and CRM connections can be migrated.');
        }

        self::crm();
    }

    public static function crm(): Connection
    {
        $crm = DB::connection('crm');
        $config = $crm->getConfig();

        // URL options and libpq overrides can redirect an otherwise local DSN.
        if (str_contains((string) config('database.connections.crm.url'), '?')
            || getenv('PGHOSTADDR') || getenv('PGSERVICE')
            || $crm->getDriverName() !== 'pgsql'
            || ! self::local($config['host'] ?? null, $config['port'] ?? null)
            || ! self::allowedName($crm->getDatabaseName(), app()->environment())) {
            throw new RuntimeException('Refusing to modify this CRM. Use local rosetta_crm or a local rosetta_*_test database in testing.');
        }

        return $crm;
    }

    private static function local(mixed $host, mixed $port): bool
    {
        return in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)
            && filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) !== false;
    }

    private static function allowedName(string $database, string $environment): bool
    {
        return match ($environment) {
            'local' => $database === 'rosetta_crm',
            'testing' => (bool) preg_match('/\Arosetta_[a-z0-9_]+_test\z/', $database),
            default => false,
        };
    }

    public static function parityUrl(): string
    {
        if (! app()->environment('testing')) {
            throw new RuntimeException('Parity requires the testing environment.');
        }

        $config = self::crm()->getConfig();
        $credentials = rawurlencode($config['username']);
        if (($config['password'] ?? '') !== '') {
            $credentials .= ':'.rawurlencode($config['password']);
        }
        $host = $config['host'] === '::1' ? '[::1]' : $config['host'];

        return "postgres://{$credentials}@{$host}:{$config['port']}/{$config['database']}";
    }

    public static function workerUrl(string $worker): string
    {
        $url = (string) env(strtoupper($worker).'_TEST_DATABASE_URL');
        $parts = parse_url($url);
        if (! in_array($parts['scheme'] ?? null, ['postgres', 'postgresql'], true)
            || isset($parts['query']) || isset($parts['fragment'])
            || ! self::local($parts['host'] ?? null, $parts['port'] ?? 5432)
            || ! self::allowedName(substr($parts['path'] ?? '', 1), 'testing')) {
            throw new RuntimeException("Use a local rosetta_*_test database for the {$worker} worker.");
        }

        return $url;
    }
}
