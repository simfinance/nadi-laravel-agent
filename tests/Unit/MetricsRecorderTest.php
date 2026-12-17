<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Orchestra\Testbench\TestCase;

class MetricsRecorderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        @unlink(storage_path('framework/cache/nadi/application-metrics.json'));
    }

    public function test_it_collects_and_resets_application_metrics(): void
    {
        $recorder = new MetricsRecorder();

        $recorder->recordHttpRequest(200, 10.5);
        $recorder->recordHttpRequest(404, 20.0);
        $recorder->recordHttpRequest(500, 30.0);
        $recorder->recordException();
        $recorder->recordDatabaseQuery(4.5);
        $recorder->recordCacheHit();
        $recorder->recordCacheMiss();
        $recorder->recordOutboundHttpFailure();

        $result = $recorder->collect('application');

        self::assertSame('available', $result['status']);
        self::assertSame(3, $result['metrics']['http_requests_total']);
        self::assertSame(1, $result['metrics']['http_4xx_total']);
        self::assertSame(1, $result['metrics']['http_5xx_total']);
        self::assertSame(1, $result['metrics']['exceptions_total']);
        self::assertSame(1, $result['metrics']['database_queries_total']);
        self::assertSame(1, $result['metrics']['cache_hits_total']);
        self::assertSame(1, $result['metrics']['cache_misses_total']);
        self::assertSame(1, $result['metrics']['outbound_http_failures_total']);
        self::assertSame(60.5, $result['metrics']['http_response_time_ms_sum']);
        self::assertEquals(30.0, $result['metrics']['http_response_time_ms_max']);
        self::assertSame(4.5, $result['metrics']['database_query_time_ms_sum']);

        $nextResult = $recorder->collect('application');

        self::assertSame(0, $nextResult['metrics']['http_requests_total']);
        self::assertSame(0, $nextResult['metrics']['database_queries_total']);
    }

    public function test_it_collects_allowlisted_custom_metrics_without_unbounded_cardinality(): void
    {
        config([
            'nadi-agent.metrics.custom_metric_names' => [
                'active_subscriptions',
                'orders_processed_total',
            ],
        ]);

        $recorder = new MetricsRecorder();
        $recorder->setCustomMetric('active_subscriptions', 12);
        $recorder->setCustomMetric('orders_processed_total', 125);
        $recorder->setCustomMetric('customer_email', 1);
        $recorder->setCustomMetric('active_subscriptions', INF);

        $first = $recorder->collect('application');
        $second = $recorder->collect('application');

        self::assertSame([
            'active_subscriptions' => 12.0,
            'orders_processed_total' => 125.0,
        ], $first['metrics']['custom_metrics']);
        self::assertSame($first['metrics']['custom_metrics'], $second['metrics']['custom_metrics']);
    }

    public function test_it_collects_bounded_application_events_without_payload_data(): void
    {
        $recorder = new MetricsRecorder();

        $recorder->recordException();
        $recorder->recordQueueJob(true, 12.5);
        $recorder->recordScheduledTask(true, 30.0);
        $recorder->recordOutboundHttpFailure();

        $result = $recorder->collectEvents();

        self::assertSame('available', $result['status']);
        self::assertCount(4, $result['events']);
        self::assertSame([
            'application_exception',
            'queue_job_failed',
            'scheduled_task_failed',
            'outbound_http_failure',
        ], array_column($result['events'], 'event_type'));
        self::assertArrayNotHasKey('message', $result['events'][0]);
        self::assertArrayNotHasKey('context', $result['events'][0]);
        self::assertSame([], $recorder->collectEvents()['events']);
    }

    public function test_it_bounds_event_buffer_and_reports_dropped_events(): void
    {
        $recorder = new MetricsRecorder();

        for ($index = 0; $index < 105; $index++) {
            $recorder->recordOutboundHttpFailure();
        }

        $result = $recorder->collectEvents();

        self::assertCount(100, $result['events']);
        self::assertSame(5, $result['dropped_total']);
    }

    public function test_it_collects_queue_and_scheduler_job_performance(): void
    {
        $recorder = new MetricsRecorder();

        $recorder->recordQueueJob(false, 12.5);
        $recorder->recordQueueJob(true, 20.0);
        $recorder->recordScheduledTask(false, 30.0);
        $recorder->recordScheduledTask(true, 40.0);

        $queue = $recorder->collect('queue');
        $scheduler = $recorder->collect('scheduler');

        self::assertSame(1, $queue['metrics']['jobs_processed_total']);
        self::assertSame(1, $queue['metrics']['jobs_failed_total']);
        self::assertEquals(32.5, $queue['metrics']['job_processing_time_ms_sum']);
        self::assertSame(2, $scheduler['metrics']['scheduled_tasks_total']);
        self::assertSame(1, $scheduler['metrics']['scheduled_tasks_failed_total']);
        self::assertEquals(70.0, $scheduler['metrics']['scheduled_task_runtime_ms_sum']);
    }
}
