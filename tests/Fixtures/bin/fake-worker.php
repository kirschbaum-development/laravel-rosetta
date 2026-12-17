<?php

/*
 * A stand-in for a Laravel Go or Laravel Rust app's
 * `queue:work redis --queue=… --stop-when-empty`, for ForeignWorker's tests.
 *
 * It finds the job in the same Redis keys, and prints the same lines the
 * real workers print. FAKE_WORKER_MODE picks what happens to the job, and
 * FAKE_WORKER_DUMP names a file to write its directory, arguments and
 * environment to. It talks to Redis over a socket, so it needs no extension.
 */

$queue = null;

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--queue=')) {
        $queue = substr($argument, 8);
    }
}

if ($dump = getenv('FAKE_WORKER_DUMP')) {
    file_put_contents($dump, json_encode(['cwd' => getcwd(), 'argv' => array_slice($argv, 1), 'env' => getenv()]));
}

$url = parse_url((string) getenv('REDIS_URL'));
$socket = fsockopen($url['host'] ?? '127.0.0.1', $url['port'] ?? 6379);

$command = function (string ...$parts) use ($socket) {
    fwrite($socket, '*'.count($parts)."\r\n".implode('', array_map(fn ($part) => '$'.strlen($part)."\r\n{$part}\r\n", $parts)));

    $read = function () use ($socket, &$read) {
        $line = rtrim((string) fgets($socket), "\r\n");

        return match ($line[0] ?? '') {
            '+', ':' => substr($line, 1),
            '-' => throw new RuntimeException(substr($line, 1)),
            '$' => (int) substr($line, 1) < 0 ? null : substr((string) stream_get_contents($socket, (int) substr($line, 1) + 2), 0, -2),
            '*' => array_map(fn () => $read(), range(1, max(0, (int) substr($line, 1))) ?: []),
            default => null,
        };
    };

    return $read();
};

$command('SELECT', (string) (getenv('REDIS_DB') ?: '0'));

$payloads = (array) $command('HVALS', "queues:{{$queue}}:payloads");
$name = $payloads === [] ? 'nothing' : json_decode((string) $payloads[0])->job;
$consume = fn () => $command('DEL', "queues:{{$queue}}", "queues:{{$queue}}:payloads", "queues:{{$queue}}:attempts", "queues:{{$queue}}:notify");

echo "Processing jobs from `redis:{$queue}`. Press Ctrl+C to stop.\n";

switch (getenv('FAKE_WORKER_MODE') ?: 'succeed') {
    case 'succeed':
        $consume();
        fwrite(STDERR, "◆ {$name}  \e[2m12.3ms\e[0m\n");
        break;
    case 'fail':
        $consume();
        fwrite(STDERR, "■ {$name} failed  45.2ms\nThe run has no contacts.\n");
        break;
    case 'retry-then-succeed':
        $consume();
        fwrite(STDERR, "▲ {$name} retrying  3.1ms\ndeadlock detected\n◆ {$name}  9.0ms\n");
        break;
    case 'long-success':
        $consume();
        fwrite(STDERR, "◆ {$name}  \e[2m1m 5s\e[0m\n");
        break;
    case 'long-retry-then-fail':
        $consume();
        fwrite(STDERR, "▲ {$name} retrying  2h 15m\n  connection lost\n");
        fwrite(STDERR, "■ {$name} failed  4d 6h\n  retries exhausted\n");
        break;
    case 'logs-only':
        $consume();
        fwrite(STDERR, "{$name}  started\n");
        fwrite(STDERR, "{$name} failed  after 1m 5s\n");
        fwrite(STDERR, "◆ {$name}  2h 15s\n");
        fwrite(STDERR, "{$name}  1m 5s remaining\n");
        fwrite(STDERR, "X {$name}  1.25s\n");
        break;
    case 'leave':
        break;
    case 'crash':
        fwrite(STDERR, "panic: the worker crashed\n");
        exit(2);
    case 'hang':
        sleep(30);
        break;
}
