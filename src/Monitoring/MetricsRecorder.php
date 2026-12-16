<?php

namespace Nadi\LaravelAgent\Monitoring;

use Throwable;

class MetricsRecorder
{
    private const GROUPS = [
        'application',
        'queue',
        'scheduler',
    ];

    public function recordHttpRequest(int $status, float $durationMs): void
    {
        $this->increment('application', 'http_requests_total');

        if ($status >= 400 && $status < 500) {
            $this->increment('application', 'http_4xx_total');
        }

        if ($status >= 500 && $status < 600) {
            $this->increment('application', 'http_5xx_total');
        }

        $this->observe('application', 'http_response_time_ms', $durationMs);
    }

    public function recordException(): void
    {
        $this->increment('application', 'exceptions_total');
    }

    public function recordDatabaseQuery(float $durationMs): void
    {
        $this->increment('application', 'database_queries_total');
        $this->observe('application', 'database_query_time_ms', $durationMs);
    }

    public function recordCacheHit(): void
    {
        $this->increment('application', 'cache_hits_total');
    }

    public function recordCacheMiss(): void
    {
        $this->increment('application', 'cache_misses_total');
    }

    public function recordOutboundHttpFailure(): void
    {
        $this->increment('application', 'outbound_http_failures_total');
    }

    public function recordQueueJob(bool $failed, ?float $durationMs): void
    {
        $this->increment(
            'queue',
            $failed ? 'jobs_failed_total' : 'jobs_processed_total'
        );

        if ($durationMs !== null) {
            $this->observe('queue', 'job_processing_time_ms', $durationMs);
        }

        if ($failed) {
            $this->increment('application', 'exceptions_total');
        }
    }

    public function recordScheduledTask(bool $failed, ?float $durationMs): void
    {
        $this->increment('scheduler', 'scheduled_tasks_total');

        if ($failed) {
            $this->increment('scheduler', 'scheduled_tasks_failed_total');
            $this->increment('application', 'exceptions_total');
        }

        if ($durationMs !== null) {
            $this->observe('scheduler', 'scheduled_task_runtime_ms', $durationMs);
        }
    }

    public function collect(string $group): array
    {
        if (! in_array($group, self::GROUPS, true)) {
            return [
                'status' => 'unavailable',
                'error_code' => 'unknown_metrics_group',
                'metrics' => [],
                'collected_at' => now()->toISOString(),
            ];
        }

        $metrics = null;
        $available = $this->mutate(function (array &$state) use ($group, &$metrics): void {
            $metrics = $state[$group];
            $state[$group] = $this->emptyGroup($group);
        });

        if (! $available || ! is_array($metrics)) {
            return [
                'status' => 'unavailable',
                'error_code' => 'metrics_storage_unavailable',
                'metrics' => [],
                'collected_at' => now()->toISOString(),
            ];
        }

        return [
            'status' => 'available',
            'metrics' => $metrics,
            'collected_at' => now()->toISOString(),
        ];
    }

    private function increment(string $group, string $metric): void
    {
        $this->mutate(function (array &$state) use ($group, $metric): void {
            $state[$group][$metric] = (int) ($state[$group][$metric] ?? 0) + 1;
        });
    }

    private function observe(string $group, string $metric, float $durationMs): void
    {
        if (! is_finite($durationMs) || $durationMs < 0) {
            return;
        }

        $this->mutate(function (array &$state) use ($group, $metric, $durationMs): void {
            $countKey = $metric . '_count';
            $sumKey = $metric . '_sum';
            $maxKey = $metric . '_max';

            $state[$group][$countKey] = (int) ($state[$group][$countKey] ?? 0) + 1;
            $state[$group][$sumKey] = round(
                (float) ($state[$group][$sumKey] ?? 0) + $durationMs,
                3
            );
            $state[$group][$maxKey] = max(
                (float) ($state[$group][$maxKey] ?? 0),
                $durationMs
            );
        });
    }

    private function mutate(callable $callback): bool
    {
        try {
            $directory = storage_path('framework/cache/nadi');

            if (
                ! is_dir($directory)
                && ! @mkdir($directory, 0755, true)
                && ! is_dir($directory)
            ) {
                return false;
            }

            $storageRoot = realpath(storage_path());
            $metricsDirectory = realpath($directory);

            if (
                ! is_string($storageRoot)
                || ! is_string($metricsDirectory)
                || is_link($directory)
                || ! str_starts_with(
                    $metricsDirectory . DIRECTORY_SEPARATOR,
                    rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                )
            ) {
                return false;
            }

            $path = $metricsDirectory . DIRECTORY_SEPARATOR . 'application-metrics.json';
            clearstatcache(true, $path);
            $pathMetadata = @lstat($path);

            if (
                is_array($pathMetadata)
                && (($pathMetadata['mode'] & 0170000) !== 0100000)
            ) {
                return false;
            }

            $handle = @fopen($path, 'c+');

            if ($handle === false) {
                return false;
            }

            try {
                $handleMetadata = fstat($handle);
                clearstatcache(true, $path);
                $currentMetadata = @lstat($path);

                if (
                    ! is_array($handleMetadata)
                    || ! is_array($currentMetadata)
                    || (($handleMetadata['mode'] & 0170000) !== 0100000)
                    || (($currentMetadata['mode'] & 0170000) !== 0100000)
                    || $handleMetadata['dev'] !== $currentMetadata['dev']
                    || $handleMetadata['ino'] !== $currentMetadata['ino']
                    || ! flock($handle, LOCK_EX)
                ) {
                    return false;
                }

                rewind($handle);
                $contents = stream_get_contents($handle, 16385);

                if (! is_string($contents) || strlen($contents) > 16384) {
                    return false;
                }

                $state = $contents === ''
                    ? $this->emptyState()
                    : json_decode($contents, true, 16, JSON_THROW_ON_ERROR);

                if (! is_array($state)) {
                    return false;
                }

                foreach (self::GROUPS as $group) {
                    if (! is_array($state[$group] ?? null)) {
                        $state[$group] = $this->emptyGroup($group);
                    }
                }

                $callback($state);

                $payload = json_encode($state, JSON_THROW_ON_ERROR);

                if (strlen($payload) > 16384) {
                    return false;
                }

                rewind($handle);
                ftruncate($handle, 0);

                if (fwrite($handle, $payload) !== strlen($payload)) {
                    return false;
                }

                fflush($handle);
                @chmod($path, 0600);

                return true;
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        } catch (Throwable) {
            return false;
        }
    }

    private function emptyState(): array
    {
        return [
            'application' => $this->emptyGroup('application'),
            'queue' => $this->emptyGroup('queue'),
            'scheduler' => $this->emptyGroup('scheduler'),
        ];
    }

    private function emptyGroup(string $group): array
    {
        return match ($group) {
            'application' => [
                'http_requests_total' => 0,
                'http_4xx_total' => 0,
                'http_5xx_total' => 0,
                'http_response_time_ms_count' => 0,
                'http_response_time_ms_sum' => 0.0,
                'http_response_time_ms_max' => 0.0,
                'exceptions_total' => 0,
                'database_queries_total' => 0,
                'database_query_time_ms_count' => 0,
                'database_query_time_ms_sum' => 0.0,
                'database_query_time_ms_max' => 0.0,
                'cache_hits_total' => 0,
                'cache_misses_total' => 0,
                'outbound_http_failures_total' => 0,
            ],
            'queue' => [
                'jobs_processed_total' => 0,
                'jobs_failed_total' => 0,
                'job_processing_time_ms_count' => 0,
                'job_processing_time_ms_sum' => 0.0,
                'job_processing_time_ms_max' => 0.0,
            ],
            'scheduler' => [
                'scheduled_tasks_total' => 0,
                'scheduled_tasks_failed_total' => 0,
                'scheduled_task_runtime_ms_count' => 0,
                'scheduled_task_runtime_ms_sum' => 0.0,
                'scheduled_task_runtime_ms_max' => 0.0,
            ],
            default => [],
        };
    }
}
