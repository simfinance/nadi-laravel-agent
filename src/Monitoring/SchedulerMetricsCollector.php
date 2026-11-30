<?php

namespace Nadi\LaravelAgent\Monitoring;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SchedulerMetricsCollector
{
    private const CACHE_PREFIX = 'nadi-agent:monitoring:v1:';

    public function collect(): array
    {
        try {
            $events = app(Schedule::class)->events();
            $dueEvents = 0;

            foreach ($events as $event) {
                if ($event->isDue(app())) {
                    $dueEvents++;
                }
            }

            return [
                'status' => count($events) === 0 ? 'no_scheduled_tasks' : 'ok',
                'scheduled_events_total' => count($events),
                'due_events' => $dueEvents,
                'tasks_finished_total' => $this->counter('scheduler_tasks_finished_total'),
                'tasks_failed_total' => $this->counter('scheduler_tasks_failed_total'),
                'last_activity_at' => $this->timestamp('scheduler_last_activity_at'),
                'checked_at' => now()->toISOString(),
            ];
        } catch (Throwable) {
            return [
                'status' => 'unavailable',
                'error_code' => 'scheduler_inspection_failed',
                'checked_at' => now()->toISOString(),
            ];
        }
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
