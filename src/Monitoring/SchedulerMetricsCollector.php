<?php

namespace Nadi\LaravelAgent\Monitoring;

use Illuminate\Support\Facades\Cache;
use Throwable;

class SchedulerMetricsCollector
{
    private const CACHE_PREFIX = 'nadi-agent:monitoring:v1:';

    public function collect(): array
    {
        $lastActivityAt = $this->timestamp('scheduler_last_activity_at');

        return [
            'status' => $lastActivityAt === null
                ? 'heartbeat_not_observed'
                : 'ok',
            'tasks_finished_total' => $this->counter('scheduler_tasks_finished_total'),
            'tasks_failed_total' => $this->counter('scheduler_tasks_failed_total'),
            'last_activity_at' => $lastActivityAt,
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