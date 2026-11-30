<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Nadi\LaravelAgent\Monitoring\ApplicationMetricsCollector;
use Nadi\LaravelAgent\Monitoring\MonitoringMetricsRecorder;
use Nadi\LaravelAgent\Monitoring\QueueMetricsCollector;
use Nadi\LaravelAgent\Monitoring\SchedulerMetricsCollector;
use Orchestra\Testbench\TestCase;

class MonitoringCollectorsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'queue.connections.sync' => [
                'driver' => 'sync',
            ],
        ]);

        Cache::flush();
    }

    public function test_it_records_safe_aggregate_request_metrics_without_route_labels(): void
    {
        $request = Request::create('/orders', 'GET');
        $request->server->set('REQUEST_TIME_FLOAT', microtime(true) - 0.025);

        $recorder = new MonitoringMetricsRecorder();
        $recorder->recordRequest($request, new Response('', 200));

        $metrics = (new ApplicationMetricsCollector())->collect();

        self::assertSame('ok', $metrics['status']);
        self::assertSame(1, $metrics['requests']['total']);
        self::assertSame(1, $metrics['requests']['responses_2xx_total']);
        self::assertSame(0, $metrics['requests']['http_errors_total']);
        self::assertGreaterThanOrEqual(0, $metrics['requests']['duration_ms_total']);
        self::assertArrayNotHasKey('routes', $metrics);
        self::assertArrayNotHasKey('request_uri', $metrics);
    }

    public function test_it_does_not_count_private_nadi_monitoring_requests(): void
    {
        $request = Request::create('/_nadi/v1/metrics', 'GET');
        $request->server->set('REQUEST_TIME_FLOAT', microtime(true) - 0.01);

        (new MonitoringMetricsRecorder())->recordRequest(
            $request,
            new Response('', 200)
        );

        $metrics = (new ApplicationMetricsCollector())->collect();

        self::assertSame(0, $metrics['requests']['total']);
    }

    public function test_sync_queue_is_reported_as_not_applicable_instead_of_zero_workers(): void
    {
        $metrics = (new QueueMetricsCollector())->collect();

        self::assertSame('not_applicable', $metrics['status']);
        self::assertSame('sync', $metrics['driver']);
        self::assertNull($metrics['pending_jobs']);
        self::assertFalse($metrics['worker_activity_observed']);
    }
}

    public function test_scheduler_without_observed_events_is_not_reported_as_failed(): void
    {
        $metrics = (new SchedulerMetricsCollector())->collect();

        self::assertSame('heartbeat_not_observed', $metrics['status']);
        self::assertSame(0, $metrics['tasks_finished_total']);
        self::assertSame(0, $metrics['tasks_failed_total']);
        self::assertNull($metrics['last_activity_at']);
    }
}
