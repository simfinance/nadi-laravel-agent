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

    private const CACHE = [];

    private static array $cache = [];

    public function check(): array
    {
        $connections = config('database.connections', []);
        $connections = is_array($connections) ? $connections : [];
        $connectionNames = array_keys($connections);

        if ($connectionNames === []) {
            $defaultConnection = config('database.default');

            if (is_string($defaultConnection) && $defaultConnection !== '') {
                $connectionNames[] = $defaultConnection;
            }
        }

        $cacheKey = hash('sha256', serialize([
            $connectionNames,
            $connections,
            config('database.default'),
        ]));
        $now = microtime(true);
        $cached = self::$cache[$cacheKey] ?? null;

        if (
            is_array($cached)
            && ($cached['expires_at'] ?? 0) > $now
            && is_array($cached['result'] ?? null)
        ) {
            $result = $cached['result'];
            $result['cache_hit'] = true;

            return $result;
        }

        $result = $this->collectConnections($connectionNames);
        $result['cache_hit'] = false;
        $result['metrics'] = $this->baselineMetrics($result);

        $cacheSeconds = max(
            1,
            min(60, (int) config('nadi-agent.database.cache_seconds', 10))
        );

        self::$cache[$cacheKey] = [
            'expires_at' => $now + $cacheSeconds,
            'result' => $result,
        ];

        return $result;
    }

    private function collectConnections(array $connectionNames): array
    {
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

    private function baselineMetrics(array $result): array
    {
        $isSuccessful = $result['status'] === 'ok';
        $lastSuccessTimestamp = null;

        if ($isSuccessful) {
            $timestamp = strtotime((string) $result['checked_at']);
            $lastSuccessTimestamp = $timestamp === false ? null : $timestamp;
        }

        return [
            'laravel_db_connection_status' => $isSuccessful ? 1 : 0,
            'laravel_db_connection_duration_seconds' => round(
                ((float) $result['latency_ms']) / 1000,
                6
            ),
            'laravel_db_last_success_timestamp' => $lastSuccessTimestamp,
            'laravel_db_probe_failures_total' => (int) $result['down_count'],
            'laravel_db_query_success' => $isSuccessful ? 1 : 0,
        ];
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
