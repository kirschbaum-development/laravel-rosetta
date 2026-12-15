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
    }

    #[WithEnv('ROSETTA_RETRY_AFTER', '180')]
    public function test_the_environment_configures_both_reservations_in_seconds(): void
    {
        $this->assertSame(180, config('queue.connections.rosetta.retry_after'));
        $this->assertSame(180, config('queue.connections.rosetta-database.retry_after'));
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
