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
                'nadi_matrix_mysql' => [
                    'driver' => 'mysql',
                ],
                'nadi_matrix_reporting' => [
                    'driver' => 'pgsql',
                ],
            ],
            'database.default' => 'nadi_matrix_mysql',
        ]);

        $mysql = Mockery::mock(Connection::class);
        $mysql->shouldReceive('getDriverName')
            ->once()
            ->andReturn('mysql');
        $mysql->shouldReceive('selectOne')
            ->once()
            ->with('SELECT /*+ MAX_EXECUTION_TIME(5000) */ 1 AS nadi_probe')
            ->andReturn((object) ['nadi_probe' => 1]);

        $reporting = Mockery::mock(Connection::class);
        $reporting->shouldReceive('getDriverName')
            ->once()
            ->andReturn('pgsql');
        $reporting->shouldReceive('transaction')
            ->once()
            ->andReturnUsing(function (callable $callback): mixed {
                return $callback();
            });
        $reporting->shouldReceive('statement')
            ->once()
            ->with("SET LOCAL statement_timeout = '5000ms'")
            ->andReturn(true);
        $reporting->shouldReceive('selectOne')
            ->once()
            ->with('SELECT 1 AS nadi_probe')
            ->andReturn((object) ['nadi_probe' => 1]);

        DB::shouldReceive('connection')
            ->once()
            ->with('nadi_matrix_mysql')
            ->andReturn($mysql);
        DB::shouldReceive('connection')
            ->once()
            ->with('nadi_matrix_reporting')
            ->andReturn($reporting);

        $result = (new DatabaseProbe())->check();

        self::assertSame('ok', $result['status']);
        self::assertSame('up', $result['connections_status']);
        self::assertSame(2, $result['connection_count']);
        self::assertSame(2, $result['up_count']);
        self::assertSame(0, $result['down_count']);
        self::assertSame('up', $result['connections']['nadi_matrix_mysql']['status']);
        self::assertSame('up', $result['connections']['nadi_matrix_reporting']['status']);
        self::assertSame('mysql', $result['connections']['nadi_matrix_mysql']['driver']);
        self::assertSame('pgsql', $result['connections']['nadi_matrix_reporting']['driver']);
        self::assertIsFloat($result['connections']['nadi_matrix_mysql']['latency_ms']);
        self::assertFalse($result['cache_hit']);
        self::assertSame(1, $result['metrics']['laravel_db_connection_status']);
        self::assertGreaterThanOrEqual(
            0,
            $result['metrics']['laravel_db_connection_duration_seconds']
        );
        self::assertNotNull($result['metrics']['laravel_db_last_success_timestamp']);
        self::assertSame(0, $result['metrics']['laravel_db_probe_failures_total']);
        self::assertSame(1, $result['metrics']['laravel_db_query_success']);
    }

    public function test_it_caches_a_recent_database_probe_result(): void
    {
        config([
            'database.connections' => [
                'nadi_cache_test' => [
                    'driver' => 'mysql',
                ],
            ],
            'database.default' => 'nadi_cache_test',
            'nadi-agent.database.cache_seconds' => 10,
        ]);

        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')
            ->once()
            ->andReturn('mysql');
        $connection->shouldReceive('selectOne')
            ->once()
            ->with('SELECT /*+ MAX_EXECUTION_TIME(5000) */ 1 AS nadi_probe')
            ->andReturn((object) ['nadi_probe' => 1]);

        DB::shouldReceive('connection')
            ->once()
            ->with('nadi_cache_test')
            ->andReturn($connection);

        $probe = new DatabaseProbe();
        $first = $probe->check();
        $second = $probe->check();

        self::assertFalse($first['cache_hit']);
        self::assertTrue($second['cache_hit']);
        self::assertSame($first['checked_at'], $second['checked_at']);
        self::assertSame($first['metrics'], $second['metrics']);
    }

    public function test_it_reports_failed_connections_without_exposing_exception_messages(): void
    {
        config([
            'database.connections' => [
                'nadi_failure_test' => [
                    'driver' => 'mysql',
                ],
            ],
            'database.default' => 'nadi_failure_test',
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
            ->with('nadi_failure_test')
            ->andReturn($connection);

        $result = (new DatabaseProbe())->check();
        $databaseJson = json_encode($result, JSON_THROW_ON_ERROR);

        self::assertSame('failed', $result['status']);
        self::assertSame('down', $result['connections_status']);
        self::assertSame(1, $result['down_count']);
        self::assertSame('down', $result['connections']['nadi_failure_test']['status']);
        self::assertSame('database_connection_failed', $result['connections']['nadi_failure_test']['error_code']);
        self::assertSame(0, $result['metrics']['laravel_db_connection_status']);
        self::assertSame(1, $result['metrics']['laravel_db_probe_failures_total']);
        self::assertSame(0, $result['metrics']['laravel_db_query_success']);
        self::assertStringNotContainsString('do-not-disclose', $databaseJson);
    }

    public function test_it_returns_unknown_when_no_database_connection_is_configured(): void
    {
        config([
            'database.connections' => [],
            'database.default' => null,
        ]);

        $result = (new DatabaseProbe())->check();

        self::assertSame('failed', $result['status']);
        self::assertSame('unknown', $result['connections_status']);
        self::assertSame(0, $result['connection_count']);
        self::assertSame([], $result['connections']);
        self::assertSame(0, $result['metrics']['laravel_db_connection_status']);
    }

    public function test_database_failures_are_returned_as_successful_observations_for_central(): void
    {
        $databaseProbe = Mockery::mock(DatabaseProbe::class);
        $databaseProbe->shouldReceive('check')
            ->once()
            ->andReturn([
                'status' => 'failed',
                'driver' => null,
                'latency_ms' => 4.2,
                'checked_at' => now()->toISOString(),
                'cache_hit' => false,
                'error_code' => 'database_connection_failed',
                'connections_status' => 'down',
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
        self::assertSame('failed', $payload['data']['status']);
        self::assertSame('database_connection_failed', $payload['data']['error_code']);
        self::assertSame('down', $payload['data']['connections']['primary']['status']);
    }
}
