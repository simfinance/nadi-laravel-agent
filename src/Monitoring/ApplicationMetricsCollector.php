<?php

namespace Nadi\LaravelAgent\Monitoring;

use Illuminate\Support\Facades\Cache;
use Throwable;

class ApplicationMetricsCollector
{
    private const CACHE_PREFIX = 'nadi-agent:monitoring:v1:';

    public function collect(): array
    {
        return [
            'status' => 'ok',
            'source' => 'laravel_application',
            'runtime' => [
                'php_version' => PHP_VERSION,
                'laravel_version' => app()->version(),
                'memory_usage_bytes' => memory_get_usage(true),
                'memory_peak_bytes' => memory_get_peak_usage(true),
                'process_uptime_seconds' => $this->processUptime(),
            ],
            'requests' => [
                'total' => $this->counter('requests_total'),
                'http_errors_total' => $this->counter('http_errors_total'),
                'responses_2xx_total' => $this->counter('responses_2xx_total'),
                'responses_3xx_total' => $this->counter('responses_3xx_total'),
                'responses_4xx_total' => $this->counter('responses_4xx_total'),
                'responses_5xx_total' => $this->counter('responses_5xx_total'),
                'duration_ms_total' => $this->counter('request_duration_ms_total'),
                'duration_buckets' => [
                    'le_10ms' => $this->counter('request_duration_le_10ms_total'),
                    'le_50ms' => $this->counter('request_duration_le_50ms_total'),
                    'le_100ms' => $this->counter('request_duration_le_100ms_total'),
                    'le_500ms' => $this->counter('request_duration_le_500ms_total'),
                    'le_1000ms' => $this->counter('request_duration_le_1000ms_total'),
                    'gt_1000ms' => $this->counter('request_duration_gt_1000ms_total'),
                ],
            ],
            'exceptions' => [
                'total' => $this->counter('exceptions_total'),
            ],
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

    private function processUptime(): ?float
    {
        if (! defined('LARAVEL_START')) {
            return null;
        }

        return round(max(0, microtime(true) - (float) constant('LARAVEL_START')), 3);
    }
}
