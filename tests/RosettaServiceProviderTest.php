<?php

namespace Rosetta\Tests;

use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Orchestra\Testbench\Attributes\WithConfig;
use Orchestra\Testbench\Attributes\WithEnv;
use Orchestra\Testbench\TestCase;
use Rosetta\RosettaServiceProvider;

#[WithEnv('ROSETTA_DB_CONNECTION', 'shared')]
class RosettaServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [RosettaServiceProvider::class];
    }

    public function test_default_connections_reserve_jobs_for_ninety_seconds(): void
    {
        $this->assertSame(90, config('queue.connections.rosetta.retry_after'));
        $this->assertSame(90, config('queue.connections.rosetta-database.retry_after'));
        $this->assertSame(90, config('queue.connections.rosetta-sqs.retry_after'));
    }

    #[WithEnv('ROSETTA_RETRY_AFTER', '180')]
    public function test_the_environment_configures_reservations_in_seconds(): void
    {
        $this->assertSame(180, config('queue.connections.rosetta.retry_after'));
        $this->assertSame(180, config('queue.connections.rosetta-database.retry_after'));
        $this->assertSame(180, config('queue.connections.rosetta-sqs.retry_after'));
    }

    #[WithEnv('ROSETTA_QUEUE', 'portable')]
    #[WithConfig('queue.connections.sqs', ['driver' => 'sqs', 'region' => 'eu-west-1', 'queue' => 'serialized', 'suffix' => '-production'])]
    public function test_sqs_inherits_the_client_configuration_but_not_the_serialized_queue(): void
    {
        $this->assertSame('rosetta-sqs', config('queue.connections.rosetta-sqs.driver'));
        $this->assertSame('eu-west-1', config('queue.connections.rosetta-sqs.region'));
        $this->assertSame('-production', config('queue.connections.rosetta-sqs.suffix'));
        $this->assertSame('portable', config('queue.connections.rosetta-sqs.queue'));
        $this->assertSame('serialized', config('queue.connections.sqs.queue'));
    }

    #[WithEnv('ROSETTA_RETRY_AFTER', '0')]
    public function test_an_immediately_expiring_reservation_is_rejected_before_use(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ROSETTA_RETRY_AFTER');

        Queue::connection('rosetta');
    }

    #[WithEnv('ROSETTA_RETRY_AFTER', '180')]
    #[WithConfig('queue.connections.rosetta', ['driver' => 'rosetta-redis', 'retry_after' => 300])]
    public function test_an_application_defined_connection_keeps_its_own_reservation(): void
    {
        $this->assertSame(300, config('queue.connections.rosetta.retry_after'));
        $this->assertSame(180, config('queue.connections.rosetta-database.retry_after'));
    }
}
