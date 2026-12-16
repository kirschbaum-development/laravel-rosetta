<?php

namespace Rosetta;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\ServiceProvider;
use Rosetta\Console\GenerateCommand;
use Rosetta\Console\ListCommand;
use Rosetta\Console\PortCommand;
use Rosetta\Console\TableCommand;
use Rosetta\Queue\Connectors\DatabaseRosettaConnector;
use Rosetta\Queue\Connectors\RedisRosettaConnector;
use Rosetta\Queue\Connectors\SqsRosettaConnector;

class RosettaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rosetta.php', 'rosetta');

        // Once every provider has registered, so the copy follows the app's
        // final Redis configuration.
        $this->app->booting(fn () => $this->registerDefaultConnections());

        $this->app->singleton(Registry::class, function (Application $app) {
            $registry = Registry::fromManifest($app['config']->get('rosetta.manifest'));

            foreach ($app['config']->get('rosetta.handlers', []) as $name => $handler) {
                $registry->handle($name, $handler);
            }

            return $registry;
        });

        $this->app->singleton(Rosetta::class, fn (Application $app) => new Rosetta(
            $app['queue'],
            $app[Registry::class],
            $app['config']->get('rosetta.connection'),
        ));

        $this->app->alias(Rosetta::class, 'rosetta');

        $this->callAfterResolving('queue', function (QueueManager $manager, Application $app) {
            $manager->addConnector('rosetta-redis', fn () => new RedisRosettaConnector($app['redis'], $app[Registry::class]));
            $manager->addConnector('rosetta-database', fn () => new DatabaseRosettaConnector($app['db'], $app[Registry::class]));
            $manager->addConnector('rosetta-sqs', fn () => new SqsRosettaConnector($app[Registry::class]));
        });
    }

    /**
     * Define the connections Rosetta needs, unless the app defines its own,
     * so installing the package requires no configuration:
     *
     *  - database.redis.rosetta: your default Redis connection without the key
     *    prefix, because Laravel Go and Laravel Rust never prefix queue keys;
     *  - queue.connections.rosetta: a portable queue on that Redis connection;
     *  - queue.connections.rosetta-database: a portable queue in a database
     *    shared with the Go and Rust apps, when ROSETTA_DB_CONNECTION is set;
     *  - queue.connections.rosetta-sqs: reuse Laravel's SQS client settings,
     *    but route portable jobs separately from serialized Laravel jobs.
     */
    protected function registerDefaultConnections(): void
    {
        $config = $this->app['config'];

        if (! $config->has('database.redis.rosetta')) {
            $config->set('database.redis.rosetta', array_merge(
                (array) $config->get('database.redis.default', []),
                ['prefix' => ''],
            ));
        }

        $queue = [
            // `queue:work` reads the queue name from here: this app's name.
            'queue' => $config->get('rosetta.queue') ?? $this->app->make(Registry::class)->app() ?? 'default',
            'retry_after' => $config->get('rosetta.retry_after', 90),
            'after_commit' => false,
        ];

        if (! $config->has('queue.connections.rosetta')) {
            $config->set('queue.connections.rosetta', ['driver' => 'rosetta-redis', 'connection' => 'rosetta', 'block_for' => null] + $queue);
        }

        if (! $config->has('queue.connections.rosetta-sqs') && $config->get('queue.connections.sqs.driver') === 'sqs') {
            $sqs = $config->get('queue.connections.sqs');
            $config->set('queue.connections.rosetta-sqs', [
                'driver' => 'rosetta-sqs',
                'after_commit' => $sqs['after_commit'] ?? false,
            ] + $queue + $sqs);
        }

        if (($database = $config->get('rosetta.database.connection')) && ! $config->has('queue.connections.rosetta-database')) {
            $config->set('queue.connections.rosetta-database', [
                'driver' => 'rosetta-database',
                'connection' => $database,
                'table' => $config->get('rosetta.database.table', 'jobs'),
            ] + $queue);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/rosetta.php' => config_path('rosetta.php'),
            ], 'rosetta-config');

            $this->commands([
                GenerateCommand::class,
                ListCommand::class,
                PortCommand::class,
                TableCommand::class,
            ]);
        }
    }
}
