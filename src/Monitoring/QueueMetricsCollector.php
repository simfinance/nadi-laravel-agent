<?php

namespace Nadi\LaravelAgent\Monitoring;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Throwable;

class QueueMetricsCollector
{
    private const CACHE_PREFIX = 'nadi-agent:monitoring:v1:';

    public function collect(): array
    {
        $connectionName = config('queue.default');

        if (! is_string($connectionName) || $connectionName === '') {
            return $this->unavailable('queue_connection_not_configured');
        }

        $connectionConfig = config('queue.connections.' . $connectionName, []);
        $driver = is_array($connectionConfig)
            ? (string) ($connectionConfig['driver'] ?? 'unknown')
            : 'unknown';
        $queueName = is_array($connectionConfig)
            ? (string) ($connectionConfig['queue'] ?? 'default')
            : 'default';

        $pendingJobs = null;
        $status = 'ok';

        if ($driver === 'sync') {
            $status = 'not_applicable';
        } else {
            try {
                $pendingJobs = max(
                    0,
                    (int) Queue::connection($connectionName)->size($queueName)
                );
            } catch (Throwable) {
                return $this->unavailable('queue_size_unavailable');
            }
        }

        return [
            'status' => $status,
            'driver' => $driver,
            'pending_jobs' => $pendingJobs,
            'jobs_processed_total' => $this->counter('queue_jobs_processed_total'),
            'jobs_failed_total' => $this->counter('queue_jobs_failed_total'),
            'last_worker_activity_at' => $this->timestamp('queue_last_worker_activity_at'),
            'worker_activity_observed' => $this->timestamp('queue_last_worker_activity_at') !== null,
            'checked_at' => now()->toISOString(),
        ];
    }

    private function unavailable(string $errorCode): array
    {
        return [
            'status' => 'unavailable',
            'error_code' => $errorCode,
            'checked_at' => now()->toISOString(),
        ];
    }

    private function counter(string $metric): int
    {
        try {
            return max(
                0,
                (int) Cache::get(self::CACHE_PREFIX . $metric, 0)
            );
        } catch (Throwable) {
            return 0;
        }
    }

    private function timestamp(string $metric): ?string
    {
        try {
            $value = Cache::get(self::CACHE_PREFIX . $metric);

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
