<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Portable connection
    |--------------------------------------------------------------------------
    |
    | The queue connection portable jobs are dispatched to. Rosetta defines a
    | "rosetta" connection on your default Redis connection (without its key
    | prefix). For Redis, the producer and worker share a Redis server and
    | logical database. For a shared database queue, set ROSETTA_CONNECTION
    | to "rosetta-database" and configure the database connection below. For
    | Amazon SQS, choose "rosetta-sqs" and configure Laravel's sqs connection.
    |
    */

    'connection' => env('ROSETTA_CONNECTION', 'rosetta'),

    /*
    |--------------------------------------------------------------------------
    | This app's queue
    |--------------------------------------------------------------------------
    |
    | The queue this app's worker reads. By default it is the app's name in
    | rosetta.json, which is also the queue the contracts route this app's
    | jobs to, so `php artisan queue:work rosetta` needs no --queue option.
    |
    */

    'queue' => env('ROSETTA_QUEUE'),

    /*
    |--------------------------------------------------------------------------
    | Job reservation (seconds)
    |--------------------------------------------------------------------------
    |
    | PHP workers do not renew reservations. Keep this several seconds above
    | the longest PHP job or worker timeout to avoid duplicate processing.
    | For SQS this is the visibility timeout, at most 43,200 seconds.
    |
    */

    'retry_after' => filter_var(env('ROSETTA_RETRY_AFTER', 90), FILTER_VALIDATE_INT),

    /*
    |--------------------------------------------------------------------------
    | Shared database (optional)
    |--------------------------------------------------------------------------
    |
    | To keep portable jobs in a database instead of Redis, name a database
    | connection the Go and Rust apps also use. Rosetta then defines a
    | "rosetta-database" queue connection; create its table with
    | `php artisan rosetta:table`.
    |
    */

    'database' => [
        'connection' => env('ROSETTA_DB_CONNECTION'),
        'table' => env('ROSETTA_DB_TABLE', 'jobs'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Generated manifest
    |--------------------------------------------------------------------------
    |
    | The class `rosetta:generate` writes for this app. It lists every
    | portable job in the contracts: its class, consumer, queue, retry
    | policy, and (for jobs this app consumes) its handler.
    |
    */

    'manifest' => env('ROSETTA_MANIFEST', 'App\\Rosetta\\Manifest'),

    /*
    |--------------------------------------------------------------------------
    | Handlers
    |--------------------------------------------------------------------------
    |
    | Override or add handlers by job name. Handlers for jobs this app
    | consumes default to App\Rosetta\Handlers\{Job}Handler.
    |
    */

    'handlers' => [
        // 'podcasts.process' => App\Rosetta\Handlers\ProcessPodcastHandler::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Code generation
    |--------------------------------------------------------------------------
    |
    | The monorepo's rosetta.json describes the contracts and the apps to
    | generate code for. By default, it is looked up from this app's base
    | path upwards.
    |
    */

    'config_file' => env('ROSETTA_CONFIG_FILE'),

];
