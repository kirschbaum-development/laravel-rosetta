<?php

namespace Rosetta\Queue;

use Illuminate\Queue\SqsQueue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Rosetta\Jobs\SqsRosettaJob;
use Rosetta\Registry;

/**
 * Laravel Go and Rust wrap the v1 JSON string in a second, SQS-specific
 * envelope. Laravel PHP's normal SqsJob expects a serialized PHP command.
 */
class SqsRosettaQueue extends RosettaQueue
{
    private const MAX_DELAY = 900;

    /** @var array<string, string> */
    private array $urls = [];

    public function __construct(
        Registry $registry,
        private SqsQueue $sqs,
        string $default = 'default',
        int $retryAfter = 90,
        private int $blockFor = 0,
        $dispatchAfterCommit = false,
    ) {
        parent::__construct($registry, $default, $retryAfter, $dispatchAfterCommit);

        if ($retryAfter > 43200 || $blockFor < 0 || $blockFor > 20) {
            throw new InvalidArgumentException('SQS requires retry_after of 1–43200 seconds and block_for of 0–20 seconds.');
        }
    }

    private function url(?string $queue): string
    {
        $url = $this->sqs->getQueue($this->getQueue($queue));

        // Without an account prefix Laravel produces "/name". Resolve the
        // physical name (including the suffix) in the caller's AWS account.
        if (str_starts_with($url, '/')) {
            return $this->urls[$url] ??= $this->sqs->getSqs()->getQueueUrl(['QueueName' => ltrim($url, '/')])['QueueUrl'];
        }

        return $url;
    }

    protected function store(string $queue, string $payload, int $delay): void
    {
        $metadata = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        $envelope = ['payload' => $payload];
        if (isset($metadata['group'])) {
            $envelope['group'] = $metadata['group'];
        }
        if ($delay > self::MAX_DELAY) {
            $envelope['available_at'] = now()->getTimestamp() + $delay;
        }

        $this->send($this->url($queue), $envelope, $delay, $metadata['deduplication_id'] ?? null);
    }

    private function send(string $url, array $envelope, int $delay, ?string $deduplicationId = null): void
    {
        $body = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($body) > 1048576) {
            throw new InvalidArgumentException('The portable SQS message exceeds 1 MiB. Pass an ID instead of the full data.');
        }

        $message = ['QueueUrl' => $url, 'MessageBody' => $body];
        if (isset($envelope['group'])) {
            $message['MessageGroupId'] = $envelope['group'];
        }
        if (str_ends_with($url, '.fifo')) {
            if ($delay > 0) {
                throw new InvalidArgumentException('SQS FIFO queues do not support per-message delays.');
            }
            $message['MessageGroupId'] ??= basename($url);
            $message['MessageDeduplicationId'] = $deduplicationId ?? (string) Str::uuid7();
        } elseif ($delay > 0) {
            $message['DelaySeconds'] = min($delay, self::MAX_DELAY);
        }

        $this->sqs->getSqs()->sendMessage($message);
    }

    public function pop($queue = null): ?SqsRosettaJob
    {
        $queue = $this->getQueue($queue);
        $url = $this->url($queue);
        $client = $this->sqs->getSqs();

        while (true) {
            $result = $client->receiveMessage([
                'QueueUrl' => $url,
                'MaxNumberOfMessages' => 1,
                'AttributeNames' => ['ApproximateReceiveCount'],
                'VisibilityTimeout' => $this->retryAfter,
                'WaitTimeSeconds' => $this->blockFor,
            ]);
            $message = $result['Messages'][0] ?? null;
            if ($message === null) {
                return null;
            }

            $body = $message['Body'];
            $envelope = json_decode($body, true);
            // Unwrapped v1 payloads are valid too. Leave unreadable messages
            // intact for RosettaJob's normal failure handling.
            if (is_string($envelope['payload'] ?? null) && ! ($envelope['cached'] ?? false)
                && is_int($envelope['available_at'] ?? 0) && is_string($envelope['group'] ?? '')) {
                $remaining = ($envelope['available_at'] ?? 0) - now()->getTimestamp();
                if ($remaining <= 0) {
                    $body = $envelope['payload'];
                } elseif (! str_ends_with($url, '.fifo')) {
                    // SQS only delays up to 15 minutes per send. Forward the
                    // remaining delay before acknowledging this hop.
                    if ($remaining <= self::MAX_DELAY) {
                        unset($envelope['available_at']);
                    }
                    $this->send($url, $envelope, $remaining);
                    $client->deleteMessage(['QueueUrl' => $url, 'ReceiptHandle' => $message['ReceiptHandle']]);

                    continue;
                }
            }

            return new SqsRosettaJob(
                $this->container, $this->registry, $body, $this->connectionName, $queue,
                $client, $url, $message, $this->retryAfter,
            );
        }
    }

    public function size($queue = null): int
    {
        return $this->sqs->size($this->url($queue));
    }

    public function pendingSize($queue = null): int
    {
        return $this->sqs->pendingSize($this->url($queue));
    }

    public function delayedSize($queue = null): int
    {
        return $this->sqs->delayedSize($this->url($queue));
    }

    public function reservedSize($queue = null): int
    {
        return $this->sqs->reservedSize($this->url($queue));
    }

    public function creationTimeOfOldestPendingJob($queue = null)
    {
        return null;
    }

    public function clear($queue): int
    {
        $url = $this->url($queue);
        $size = $this->sqs->size($url);
        $this->sqs->getSqs()->purgeQueue(['QueueUrl' => $url]);

        return $size;
    }
}
