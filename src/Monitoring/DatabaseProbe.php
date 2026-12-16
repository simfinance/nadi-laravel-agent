<?php

namespace Nadi\LaravelAgent\Monitoring;

use Illuminate\Support\Facades\DB;
use Throwable;

class DatabaseProbe
{
    private const SUPPORTED_METRIC_DRIVERS = [
        'mysql',
        'pgsql',
        'sqlite',
    ];

    public function check(): array
    {
        $connections = config('database.connections', []);
        $connectionNames = array_keys(is_array($connections) ? $connections : []);

        if ($connectionNames === []) {
            $defaultConnection = config('database.default');

            if (is_string($defaultConnection) && $defaultConnection !== '') {
                $connectionNames[] = $defaultConnection;
            }
        }

        $results = [];
        $upCount = 0;
        $downCount = 0;

        foreach ($connectionNames as $connectionName) {
            $result = $this->checkConnection((string) $connectionName);
            $results[$connectionName] = $result;

            if ($result['status'] === 'up') {
                $upCount++;
            } else {
                $downCount++;
            }
        }

        if ($connectionNames === []) {
            $connectionsStatus = 'unknown';
        } elseif ($downCount === 0) {
            $connectionsStatus = 'up';
        } elseif ($upCount === 0) {
            $connectionsStatus = 'down';
        } else {
            $connectionsStatus = 'degraded';
        }

        $defaultName = config('database.default');
        $defaultResult = is_string($defaultName)
            ? ($results[$defaultName] ?? null)
            : null;

        if ($defaultResult === null && $results !== []) {
            $defaultResult = reset($results);
        }

        $checkedAt = $defaultResult['checked_at'] ?? now()->toISOString();
        $latency = $defaultResult['latency_ms'] ?? 0.0;
        $metricStatus = 'failed';
        $driver = null;
        $errorCode = 'no_database_connections_configured';

        if (is_array($defaultResult)) {
            if (
                $defaultResult['status'] === 'up'
                && in_array($defaultResult['driver'], self::SUPPORTED_METRIC_DRIVERS, true)
            ) {
                $metricStatus = 'ok';
                $driver = $defaultResult['driver'];
                $errorCode = null;
            } elseif ($defaultResult['status'] === 'up') {
                $errorCode = 'unsupported_database_driver';
            } else {
                $errorCode = $defaultResult['error_code'];
            }
        }

        $result = [
            'status' => $metricStatus,
            'driver' => $driver,
            'latency_ms' => $latency,
            'checked_at' => $checkedAt,
            'cache_hit' => false,
            'connections_status' => $connectionsStatus,
            'connection_count' => count($connectionNames),
            'up_count' => $upCount,
            'down_count' => $downCount,
            'connections' => $results,
        ];

        if ($errorCode !== null) {
            $result['error_code'] = $errorCode;
        }

        return $result;
    }

    private function checkConnection(string $connectionName): array
    {
        $startedAt = microtime(true);
        $checkedAt = now()->toISOString();

        try {
            $connection = DB::connection($connectionName);
            $driver = $connection->getDriverName();

            if ($driver === 'mysql') {
                $connection->selectOne(
                    'SELECT /*+ MAX_EXECUTION_TIME(5000) */ 1 AS nadi_probe'
                );
            } elseif ($driver === 'pgsql') {
                $connection->transaction(function () use ($connection): void {
                    $connection->statement(
                        "SET LOCAL statement_timeout = '5000ms'"
                    );
                    $connection->selectOne('SELECT 1 AS nadi_probe');
                });
            } else {
                $connection->selectOne('SELECT 1 AS nadi_probe');
            }

            return [
                'status' => 'up',
                'driver' => $driver,
                'latency_ms' => $this->elapsedMilliseconds($startedAt),
                'checked_at' => $checkedAt,
            ];
        } catch (Throwable $exception) {
            return [
                'status' => 'down',
                'driver' => $this->configuredDriver($connectionName),
                'latency_ms' => $this->elapsedMilliseconds($startedAt),
                'checked_at' => $checkedAt,
                'error_code' => $this->errorCode($exception),
            ];
        }
    }

    private function configuredDriver(string $connectionName): ?string
    {
        $driver = config('database.connections.' . $connectionName . '.driver');

        return is_string($driver) && $driver !== ''
            ? $driver
            : null;
    }

    private function errorCode(Throwable $exception): string
    {
        $current = $exception;

        while ($current !== null) {
            $code = strtoupper((string) $current->getCode());

            if (preg_match('/^[A-Z0-9]{5}$/D', $code) === 1) {
                return 'sqlstate_' . strtolower($code);
            }

            $current = $current->getPrevious();
        }

        return 'database_connection_failed';
    }

    private function elapsedMilliseconds(float $startedAt): float
    {
        return round((microtime(true) - $startedAt) * 1000, 2);
    }
}
