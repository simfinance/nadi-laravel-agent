<?php

namespace Nadi\LaravelAgent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\App;
use Nadi\LaravelAgent\Monitoring\DatabaseProbe;
use Nadi\LaravelAgent\Monitoring\QueueWorkerInspector;
use Nadi\LaravelAgent\Monitoring\SchedulerHeartbeat;
use Nadi\LaravelAgent\Monitoring\ApplicationLogReader;

class BridgeController extends Controller
{
    public function health(): JsonResponse
    {
        return $this->success([
            'status' => 'ok',
            'timestamp' => now()->toISOString(),
        ]);
    }

    public function metrics(): JsonResponse
    {
        $timestamp = now()->toISOString();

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
            ],
        ]);
    }

    public function database(DatabaseProbe $databaseProbe): JsonResponse
    {
        $result = $databaseProbe->check();
        $statusCode = $result['status'] === 'ok' ? 200 : 503;

        return response()->json([
            'success' => $result['status'] === 'ok',
            'data' => $result,
        ], $statusCode);
    }

    public function queue(QueueWorkerInspector $queueWorkerInspector): JsonResponse
    {
        try {
            $data = $queueWorkerInspector->collect();

            if ($data['status'] === 'unsupported') {
                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'queue_driver_unsupported',
                        'message' => 'Queue worker monitoring is not supported for the configured queue driver.',
                        'capability' => 'queue_monitoring',
                    ],
                ], 501);
            }

            return $this->success($data);
        } catch (\Throwable) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'queue_process_inspection_unavailable',
                    'message' => 'Queue worker process inspection is unavailable.',
                ],
            ], 503);
        }
    }

    public function scheduler(SchedulerHeartbeat $schedulerHeartbeat): JsonResponse
    {
        return $this->success($schedulerHeartbeat->collect());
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
