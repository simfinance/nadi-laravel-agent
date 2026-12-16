<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Mockery;
use Nadi\LaravelAgent\Http\Controllers\BridgeController;
use Nadi\LaravelAgent\Monitoring\DatabaseProbe;
use Orchestra\Testbench\TestCase;
use PDOException;

class DatabaseProbeTest extends TestCase
{
    public function test_it_checks_every_configured_database_connection(): void
    {
        config([
            'database.connections' => [
                'mysql' => [
                    'driver' => 'mysql',
                ],
                'reporting' => [
                    'driver' => 'pgsql',
                ],
            ],
        ]);

        $mysql = Mockery::mock(Connection::class);
        $mysql->shouldReceive('getDriverName')
            ->once()
            ->andReturn('mysql');
        $mysql->shouldReceive('selectOne')
            ->once()
            ->with('SELECT 1 AS nadi_probe')
            ->andReturn((object) ['nadi_probe' => 1]);

        $reporting = Mockery::mock(Connection::class);
        $reporting->shouldReceive('getDriverName')
            ->once()
            ->andReturn('pgsql');
        $reporting->shouldReceive('selectOne')
            ->once()
            ->with('SELECT 1 AS nadi_probe')
            ->andReturn((object) ['nadi_probe' => 1]);

        DB::shouldReceive('connection')
            ->once()
            ->with('mysql')
            ->andReturn($mysql);
        DB::shouldReceive('connection')
            ->once()
            ->with('reporting')
            ->andReturn($reporting);

        $result = (new DatabaseProbe())->check();

        self::assertSame('up', $result['status']);
        self::assertSame(2, $result['connection_count']);
        self::assertSame(2, $result['up_count']);
        self::assertSame(0, $result['down_count']);
        self::assertSame('up', $result['connections']['mysql']['status']);
        self::assertSame('up', $result['connections']['reporting']['status']);
        self::assertSame('mysql', $result['connections']['mysql']['driver']);
        self::assertSame('pgsql', $result['connections']['reporting']['driver']);
        self::assertIsFloat($result['connections']['mysql']['latency_ms']);
    }

    public function test_it_reports_failed_connections_without_exposing_exception_messages(): void
    {
        config([
            'database.connections' => [
                'primary' => [
                    'driver' => 'mysql',
                ],
            ],
        ]);

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')
            ->once()
            ->andReturn('mysql');
        $connection->shouldReceive('selectOne')
            ->once()
            ->andThrow(new PDOException('password=do-not-disclose', 2002));

        DB::shouldReceive('connection')
            ->once()
            ->with('primary')
            ->andReturn($connection);

        $result = (new DatabaseProbe())->check();
        $databaseJson = json_encode($result, JSON_THROW_ON_ERROR);

        self::assertSame('down', $result['status']);
        self::assertSame(1, $result['down_count']);
        self::assertSame('down', $result['connections']['primary']['status']);
        self::assertSame('database_connection_failed', $result['connections']['primary']['error_code']);
        self::assertStringNotContainsString('do-not-disclose', $databaseJson);
    }

    public function test_it_returns_unknown_when_no_database_connection_is_configured(): void
    {
        config([
            'database.connections' => [],
            'database.default' => null,
        ]);

        $result = (new DatabaseProbe())->check();

        self::assertSame('unknown', $result['status']);
        self::assertSame(0, $result['connection_count']);
        self::assertSame([], $result['connections']);
    }

    public function test_database_failures_are_returned_as_successful_observations_for_central(): void
    {
        $databaseProbe = Mockery::mock(DatabaseProbe::class);
        $databaseProbe->shouldReceive('check')
            ->once()
            ->andReturn([
                'status' => 'down',
                'connection_count' => 1,
                'up_count' => 0,
                'down_count' => 1,
                'connections' => [
                    'primary' => [
                        'status' => 'down',
                        'error_code' => 'database_connection_failed',
                    ],
                ],
            ]);

        $response = (new BridgeController())->database($databaseProbe);
        $payload = json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($payload['success']);
        self::assertSame('down', $payload['data']['status']);
        self::assertSame('database_connection_failed', $payload['data']['connections']['primary']['error_code']);
    }
}
