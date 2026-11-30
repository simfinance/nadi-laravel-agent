<?php

namespace Nadi\LaravelAgent\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\App;
use Nadi\LaravelAgent\Monitoring\ApplicationLogReader;
use Nadi\LaravelAgent\Monitoring\ApplicationMetricsCollector;
use Nadi\LaravelAgent\Monitoring\DatabaseProbe;
use Nadi\LaravelAgent\Monitoring\QueueMetricsCollector;
use Nadi\LaravelAgent\Monitoring\SchedulerMetricsCollector;

class BridgeController extends Controller
{
    public function health(): JsonResponse
    {
        return $this->success([
            'status' => 'ok',
            'timestamp' => now()->toISOString(),
        ]);
    }

    public function metrics(ApplicationMetricsCollector $collector): JsonResponse
    {
        return $this->success($collector->collect());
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

    public function queue(QueueMetricsCollector $collector): JsonResponse
    {
        return $this->success($collector->collect());
    }

    public function scheduler(SchedulerMetricsCollector $collector): JsonResponse
    {
        return $this->success($collector->collect());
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
}
