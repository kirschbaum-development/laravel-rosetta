<?php

namespace Rosetta\Jobs;

use Aws\Sqs\Exception\SqsException;
use Aws\Sqs\SqsClient;
use Illuminate\Container\Container;
use Rosetta\Registry;

class SqsRosettaJob extends RosettaJob
{
    private int $receivedAt;

    public function __construct(
        Container $container,
        Registry $registry,
        string $raw,
        ?string $connectionName,
        string $queue,
        private SqsClient $client,
        private string $url,
        private array $message,
        private int $retryAfter,
    ) {
        $this->receivedAt = now()->getTimestamp();
        $attempts = max(1, (int) ($message['Attributes']['ApproximateReceiveCount'] ?? 1));
        parent::__construct($container, $registry, $raw, $attempts, $connectionName, $queue);
    }

    public function getJobId()
    {
        return $this->decoded?->id ?? $this->message['MessageId'];
    }

    public function delete()
    {
        $this->acknowledge(null);
        parent::delete();
    }

    public function release($delay = 0)
    {
        $this->acknowledge(min($this->secondsUntil($delay), $this->remainingVisibility()));
        parent::release($delay);
    }

    public function renew(): bool
    {
        if ($this->isDeletedOrReleased() || $this->remainingVisibility() < $this->retryAfter) {
            return false;
        }

        return $this->acknowledge($this->retryAfter);
    }

    private function remainingVisibility(): int
    {
        // SQS measures the 12-hour limit from receipt. Allow a second for transit.
        return max(0, 43200 - (now()->getTimestamp() - $this->receivedAt) - 1);
    }

    // Release in place so SQS retains both the attempt count and FIFO order.
    private function acknowledge(?int $visibility): bool
    {
        $receipt = ['QueueUrl' => $this->url, 'ReceiptHandle' => $this->message['ReceiptHandle']];

        try {
            if ($visibility === null) {
                $this->client->deleteMessage($receipt);
            } else {
                $this->client->changeMessageVisibility($receipt + ['VisibilityTimeout' => $visibility]);
            }
        } catch (SqsException $e) {
            if (in_array($e->getAwsErrorCode(), ['ReceiptHandleIsInvalid', 'MessageNotInflight', 'AWS.SimpleQueueService.MessageNotInflight'], true)
                || ($e->getAwsErrorCode() === 'InvalidParameterValue' && str_contains(strtolower((string) $e->getAwsErrorMessage()), 'receipt'))) {
                return false;
            }

            throw $e;
        }

        return true;
    }
}
