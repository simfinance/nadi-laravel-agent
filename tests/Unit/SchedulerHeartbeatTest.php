<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Http\Controllers\BridgeController;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\SchedulerHeartbeat;
use Orchestra\Testbench\TestCase;

class SchedulerHeartbeatTest extends TestCase
{
    public function test_it_reports_unknown_until_a_scheduler_run_is_observed(): void
    {
        $heartbeat = new SchedulerHeartbeat(new ActivationStateReader());
        $result = $heartbeat->collect();

        self::assertSame('unknown', $result['status']);
        self::assertSame('missing', $result['heartbeat']['status']);
        self::assertNull($result['heartbeat']['latest_at']);
        self::assertSame('unknown', $result['last_run']['status']);
    }

    public function test_it_does_not_record_a_scheduler_heartbeat_without_an_active_grant(): void
    {
        $activationStateReader = $this->createMock(ActivationStateReader::class);
        $activationStateReader
            ->expects(self::once())
            ->method('allows')
            ->with('scheduler')
            ->willReturn(false);

        $heartbeat = new SchedulerHeartbeat($activationStateReader);
        $heartbeat->recordStart();
        $result = $heartbeat->collect();

        self::assertSame('unknown', $result['status']);
        self::assertSame('missing', $result['heartbeat']['status']);
    }

    public function test_a_successful_schedule_run_is_available_even_when_no_task_is_due(): void
    {
        $activationStateReader = $this->createMock(ActivationStateReader::class);
        $activationStateReader
            ->expects(self::exactly(2))
            ->method('allows')
            ->with('scheduler')
            ->willReturn(true);

        $heartbeat = new SchedulerHeartbeat($activationStateReader);
        $heartbeat->recordStart();
        $heartbeat->recordFinish(0);

        $result = $heartbeat->collect();

        self::assertSame('available', $result['status']);
        self::assertSame('fresh', $result['heartbeat']['status']);
        self::assertSame('completed', $result['last_run']['status']);
        self::assertSame(0, $result['last_run']['exit_code']);

        $heartbeat->clear();
    }

    public function test_scheduler_endpoint_returns_the_heartbeat_envelope(): void
    {
        $heartbeat = new SchedulerHeartbeat(new ActivationStateReader());
        $response = (new BridgeController())->scheduler($heartbeat);
        $payload = json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(true, $payload['success']);
        self::assertSame('unknown', $payload['data']['status']);
        self::assertSame('missing', $payload['data']['heartbeat']['status']);
        self::assertSame('unknown', $payload['data']['last_run']['status']);
    }
}
