<?php

namespace Nadi\LaravelAgent\Monitoring;

use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MonitoringMetricsRecorder
{
    private const CACHE_PREFIX = 'nadi-agent:monitoring:v1:';

    private const CACHE_TTL_MINUTES = 1440;

    public function recordRequest(Request $request, Response $response): void
    {
        $prefix = trim((string) config('nadi-agent.route.prefix', '_nadi/v1'), '/');
        $path = trim($request->path(), '/');

        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            return;
        }

        $this->increment('requests_total');

        $statusClass = (int) floor($response->getStatusCode() / 100);

        if ($statusClass >= 2 && $statusClass <= 5) {
            $this->increment('responses_' . $statusClass . 'xx_total');
        }

        if ($statusClass >= 4) {
            $this->increment('http_errors_total');
        }

        $startedAt = $request->server('REQUEST_TIME_FLOAT');

        if (! is_numeric($startedAt) || (float) $startedAt <= 0) {
            return;
        }

        $durationMilliseconds = max(
            0,
            (int) round((microtime(true) - (float) $startedAt) * 1000)
        );

        $this->increment('request_duration_ms_total', $durationMilliseconds);

        foreach ([10, 50, 100, 500, 1000] as $boundary) {
            if ($durationMilliseconds <= $boundary) {
                $this->increment('request_duration_le_' . $boundary . 'ms_total');

                return;
            }
        }

        $this->increment('request_duration_gt_1000ms_total');
    }

    public function recordException(MessageLogged $event): void
    {
        $exception = $event->context['exception'] ?? null;

        if ($exception instanceof Throwable) {
            $this->increment('exceptions_total');
        }
    }

    public function recordQueueActivity(): void
    {
        $this->recordTimestamp('queue_last_worker_activity_at');
    }

    public function recordQueueProcessed(): void
    {
        $this->increment('queue_jobs_processed_total');
    }

    public function recordQueueFailed(): void
    {
        $this->increment('queue_jobs_failed_total');
    }

    public function recordSchedulerActivity(): void
    {
        $this->recordTimestamp('scheduler_last_activity_at');
    }

    public function recordSchedulerFinished(): void
    {
        $this->increment('scheduler_tasks_finished_total');
    }

    public function recordSchedulerFailed(): void
    {
        $this->increment('scheduler_tasks_failed_total');
    }

    private function increment(string $metric, int $amount = 1): void
    {
        try {
            $key = self::CACHE_PREFIX . $metric;

            Cache::add($key, 0, self::CACHE_TTL_MINUTES);
            Cache::increment($key, $amount);
        } catch (Throwable) {
            // Monitoring must never interrupt the application request or worker.
        }
    }

    private function recordTimestamp(string $metric): void
    {
        try {
            Cache::put(
                self::CACHE_PREFIX . $metric,
                now()->toISOString(),
                self::CACHE_TTL_MINUTES
            );
        } catch (Throwable) {
            // Monitoring must never interrupt the application request or worker.
        }
    }
}
