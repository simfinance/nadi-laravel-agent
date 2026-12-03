<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Http\Controllers\BridgeController;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\QueueWorkerHeartbeat;
use Nadi\LaravelAgent\Monitoring\QueueWorkerInspector;
use Orchestra\Testbench\TestCase;

class QueueWorkerInspectorTest extends TestCase
{
    public function test_it_reports_sync_queue_as_unsupported_without_inventing_workers(): void
    {
        config([
            'queue.default' => 'sync',
        ]);

        $result = (new QueueWorkerInspector())->collect();

        self::assertSame('unsupported', $result['status']);
        self::assertSame('sync', $result['driver']);
        self::assertSame('available', $result['process_inspection']['status']);
        self::assertSame('linux_procfs', $result['process_inspection']['source']);
        self::assertSame('unsupported', $result['workers']['heartbeat']['status']);
        self::assertSame(0, $result['workers']['heartbeat']['fresh']);
        self::assertSame(0, $result['workers']['heartbeat']['stale']);
        self::assertSame(0, $result['workers']['heartbeat']['missing']);
    }

    public function test_it_does_not_write_worker_heartbeat_without_an_active_queue_grant(): void
    {
        $activationStateReader = $this->createMock(ActivationStateReader::class);
        $activationStateReader
            ->expects(self::once())
            ->method('allows')
            ->with('queue')
            ->willReturn(false);

        $heartbeat = new QueueWorkerHeartbeat($activationStateReader);

        $heartbeat->record();

        self::assertTrue(true);
    }

    public function test_it_returns_a_bounded_queue_response_envelope(): void
    {
        config([
            'queue.default' => 'sync',
        ]);

        $response = (new BridgeController())->queue(new QueueWorkerInspector());
        $payload = json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(true, $payload['success']);
        self::assertSame('unsupported', $payload['data']['status']);
        self::assertSame('sync', $payload['data']['driver']);
        self::assertArrayHasKey('observed_at', $payload['data']);
        self::assertArrayHasKey('process_inspection', $payload['data']);
        self::assertArrayHasKey('workers', $payload['data']);
    }
}
