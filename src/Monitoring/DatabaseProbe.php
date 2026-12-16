<?php

namespace Nadi\LaravelAgent\Monitoring;

use Illuminate\Support\Facades\DB;
use Throwable;

class DatabaseProbe
{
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
            $status = 'unknown';
        } elseif ($downCount === 0) {
            $status = 'up';
        } elseif ($upCount === 0) {
            $status = 'down';
        } else {
            $status = 'degraded';
        }

        return [
            'status' => $status,
            'connection_count' => count($connectionNames),
            'up_count' => $upCount,
            'down_count' => $downCount,
            'checked_at' => now()->toISOString(),
            'connections' => $results,
        ];
    }

    private function checkConnection(string $connectionName): array
    {
        $startedAt = microtime(true);
        $checkedAt = now()->toISOString();

        try {
            $connection = DB::connection($connectionName);
            $driver = $connection->getDriverName();
            $connection->selectOne('SELECT 1 AS nadi_probe');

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
