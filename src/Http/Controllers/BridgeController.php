<?php

namespace Nadi\LaravelAgent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\App;
use Nadi\LaravelAgent\Monitoring\ApplicationLogReader;
use Nadi\LaravelAgent\Monitoring\DatabaseProbe;
use Nadi\LaravelAgent\Monitoring\FilesystemProbe;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Nadi\LaravelAgent\Monitoring\QueueWorkerInspector;
use Nadi\LaravelAgent\Monitoring\SchedulerHeartbeat;
use Throwable;

class BridgeController extends Controller
{
    public function health(): JsonResponse
    {
        return $this->success([
            'status' => 'ok',
            'timestamp' => now()->toISOString(),
        ]);
    }

    public function metrics(
        MetricsRecorder $metricsRecorder,
        FilesystemProbe $filesystemProbe
    ): JsonResponse {
        $timestamp = now()->toISOString();
        $applicationMetrics = $metricsRecorder->collect('application');
        $cacheEventsEnabled = (bool) config(
            'nadi-agent.metrics.cache_events_enabled',
            config('cache.stores.' . config('cache.default') . '.events', true)
        );

        return $this->success([
            'timestamp' => $timestamp,
            'health' => [
                'status' => 'ok',
                'timestamp' => $timestamp,
            ],
            'info' => [
                'application_name' => config('nadi-agent.info.application_name'),
                'environment' => config('nadi-agent.info.environment'),
                'laravel_version' => App::version(),
                'php_version' => PHP_VERSION,
            ],
            'metrics' => [
                'runtime' => [
                    'memory_usage_bytes' => memory_get_usage(true),
                    'memory_peak_bytes' => memory_get_peak_usage(true),
                    'php_version' => PHP_VERSION,
                    'laravel_version' => App::version(),
                ],
                'application' => $applicationMetrics,
                'cache' => [
                    'status' => $cacheEventsEnabled ? 'available' : 'unavailable',
                    'error_code' => $cacheEventsEnabled ? null : 'cache_events_disabled',
                    'hits_total' => $applicationMetrics['metrics']['cache_hits_total'] ?? null,
                    'misses_total' => $applicationMetrics['metrics']['cache_misses_total'] ?? null,
                ],
                'storage' => $filesystemProbe->collect(),
            ],
        ]);
    }

    public function database(DatabaseProbe $databaseProbe): JsonResponse
    {
        return $this->success($databaseProbe->check());
    }

    public function queue(
        QueueWorkerInspector $queueWorkerInspector,
        MetricsRecorder $metricsRecorder
    ): JsonResponse {
        try {
            $data = $queueWorkerInspector->collect();
        } catch (Throwable) {
            $data = [
                'status' => 'unavailable',
                'error_code' => 'queue_process_inspection_unavailable',
            ];
        }

        $data['job_metrics'] = $metricsRecorder->collect('queue');

        return $this->success($data);
    }

    public function scheduler(
        SchedulerHeartbeat $schedulerHeartbeat,
        MetricsRecorder $metricsRecorder
    ): JsonResponse {
        $data = $schedulerHeartbeat->collect();
        $data['task_metrics'] = $metricsRecorder->collect('scheduler');

        return $this->success($data);
    }

    public function events(MetricsRecorder $metricsRecorder): JsonResponse
    {
        return $this->success($metricsRecorder->collectEvents());
    }

    public function applicationLogs(ApplicationLogReader $logReader): JsonResponse
    {
        return $this->success($logReader->collect());
    }

    public function info(): JsonResponse
    {
        return $this->success([
            'application_name' => config('nadi-agent.info.application_name'),
            'environment' => config('nadi-agent.info.environment'),
            'laravel_version' => App::version(),
            'php_version' => PHP_VERSION,
        ]);
    }

    private function success(array $data): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    private function notImplemented(string $capability): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'capability_not_implemented',
                'message' => 'This monitoring capability is not available in this bridge version.',
                'capability' => $capability,
            ],
        ], 501);
    }
}
