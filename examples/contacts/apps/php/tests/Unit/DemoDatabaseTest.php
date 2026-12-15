<?php

namespace Tests\Unit;

use App\Crm\DemoDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoDatabaseTest extends TestCase
{
    public function test_parity_uses_the_resolved_connection_even_when_a_url_overrides_the_fields(): void
    {
        config([
            'database.connections.crm.database' => 'rosetta_crm',
            'database.connections.crm.url' => 'postgres://demo%40user@localhost:5544/rosetta_custom_crm_test',
            'database.connections.crm.password' => '',
        ]);

        $this->assertSame('postgres://demo%40user@localhost:5544/rosetta_custom_crm_test', DemoDatabase::parityUrl());
    }

    public static function unsafeTargets(): array
    {
        return [
            ['testing', 'postgres://localhost/rosetta_crm'],
            ['testing', 'postgres://localhost/unrelated_test'],
            ['testing', 'postgres://remote.example/rosetta_crm_test'],
            ['testing', 'postgres://localhost/rosetta_crm_test?connect_via_database=other'],
            ['local', 'postgres://localhost/rosetta_crm_test'],
            ['local', 'postgres://remote.example/rosetta_crm'],
            ['production', 'postgres://localhost/rosetta_crm'],
        ];
    }

    #[DataProvider('unsafeTargets')]
    public function test_rejects_unexpected_targets_before_connecting(string $environment, string $url): void
    {
        $this->app['env'] = $environment;
        config(['database.connections.crm.url' => $url]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to modify');
        DemoDatabase::crm();
    }

    public function test_only_the_demo_crm_is_allowed_locally(): void
    {
        $this->app['env'] = 'local';
        config(['database.connections.crm.url' => 'postgres://127.0.0.1/rosetta_crm']);

        $this->assertSame('rosetta_crm', DemoDatabase::crm()->getDatabaseName());
    }
}
