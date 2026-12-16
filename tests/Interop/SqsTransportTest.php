<?php

namespace Rosetta\Tests\Interop;

use Aws\Sqs\SqsClient;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Rosetta\Tests\TestCase;
use Symfony\Component\Process\Process;

final class SqsTransportTest extends TestCase
{
    public static function queues(): array
    {
        return ['standard' => [false], 'FIFO' => [true]];
    }

    #[DataProvider('queues')]
    public function test_both_directions(bool $fifo): void
    {
        $probe = getenv('ROSETTA_PROBE');
        $this->assertTrue($probe && is_executable($probe), 'Set ROSETTA_PROBE to an executable probe.');
        $endpoint = getenv('AWS_ENDPOINT_URL_SQS');
        $this->assertMatchesRegularExpression('~^http://(127\.0\.0\.1|localhost):\d+$~', (string) $endpoint, 'Use a local SQS emulator.');
        $config = [
            'region' => 'us-east-1', 'version' => 'latest', 'endpoint' => $endpoint,
            'credentials' => ['key' => 'test', 'secret' => 'test'],
        ];
        $sqs = new SqsClient($config);
        $queue = 'interop-'.Str::uuid().($fifo ? '.fifo' : '');
        $run = fn (string $action) => (new Process([$probe, 'sqs', $action, $queue]))->mustRun();
        $url = $sqs->createQueue(['QueueName' => $queue] + ($fifo ? ['Attributes' => ['FifoQueue' => 'true']] : []))['QueueUrl'];

        try {
            config(['queue.connections.rosetta-sqs' => $config + [
                'driver' => 'rosetta-sqs', 'queue' => $queue, 'prefix' => $fifo ? '' : dirname($url),
            ]]);
            $transport = Queue::connection('rosetta-sqs');
            if (! $fifo) {
                $transport->later(3600, 'interop.ping', ['run_id' => 43]);
                $this->assertSame(1, $transport->delayedSize());
            }
            $transport->push('interop.ping', ['run_id' => 42]);
            $run('pop');
            $this->assertNull($transport->pop());

            $run('push');
            $job = $transport->pop();
            $this->assertNotNull($job);
            $this->assertSame('interop.ping', $job->getName());
            $this->assertSame(['run_id' => 42], $job->portablePayload()->dataArray());
            $this->assertSame(1, $job->attempts());
            $this->assertTrue($job->renew());
            $job->release(0);
            $retry = $transport->pop();
            $this->assertSame($job->uuid(), $retry->uuid());
            $this->assertSame(2, $retry->attempts());
            $retry->delete();
            $this->assertNull($transport->pop());
        } finally {
            $sqs->deleteQueue(['QueueUrl' => $url]);
        }
    }
}
