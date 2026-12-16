<?php

namespace Rosetta\Queue\Connectors;

use Aws\Sqs\SqsClient;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\Connectors\SqsConnector;
use LogicException;
use Rosetta\Queue\SqsRosettaQueue;
use Rosetta\Registry;

class SqsRosettaConnector implements ConnectorInterface
{
    public function __construct(protected Registry $registry) {}

    public function connect(array $config)
    {
        if (! class_exists(SqsClient::class)) {
            throw new LogicException('The rosetta-sqs driver requires the AWS SDK. Run composer require aws/aws-sdk-php.');
        }

        $config['queue'] ??= $this->registry->app() ?? 'default';

        return new SqsRosettaQueue(
            $this->registry,
            (new SqsConnector)->connect($config),
            $config['queue'],
            (int) ($config['retry_after'] ?? 90),
            (int) ($config['block_for'] ?? 0),
            $config['after_commit'] ?? false,
        );
    }
}
