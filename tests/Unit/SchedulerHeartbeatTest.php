<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Http\Controllers\BridgeController;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Nadi\LaravelAgent\Monitoring\SchedulerHeartbeat;
use Nadi\LaravelAgent\NadiAgentServiceProvider;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use ReflectionClass;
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
        $response = (new BridgeController())->scheduler($heartbeat, new MetricsRecorder());
        $payload = json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(true, $payload['success']);
        self::assertSame('unknown', $payload['data']['status']);
        self::assertSame('missing', $payload['data']['heartbeat']['status']);
        self::assertSame('unknown', $payload['data']['last_run']['status']);
    }
    public function test_a_non_zero_schedule_run_exit_code_is_degraded(): void
    {
        $activationStateReader = $this->createMock(ActivationStateReader::class);
        $activationStateReader
            ->expects(self::exactly(2))
            ->method('allows')
            ->with('scheduler')
            ->willReturn(true);

        $heartbeat = new SchedulerHeartbeat($activationStateReader);
        $heartbeat->recordStart();
        $heartbeat->recordFinish(1);

        $result = $heartbeat->collect();

        self::assertSame('degraded', $result['status']);
        self::assertSame('failed', $result['last_run']['status']);
        self::assertSame(1, $result['last_run']['exit_code']);

        $heartbeat->clear();
    }

    public function test_a_scheduler_heartbeat_older_than_180_seconds_is_unavailable(): void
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

        $staleTimestamp = now()->subSeconds(181)->toISOString();
        $path = storage_path('framework/cache/nadi/scheduler-heartbeat.json');

        file_put_contents($path, json_encode([
            'pid' => getmypid(),
            'started_at' => $staleTimestamp,
            'finished_at' => $staleTimestamp,
            'exit_code' => 0,
        ], JSON_THROW_ON_ERROR));

        $result = $heartbeat->collect();

        self::assertSame('unavailable', $result['status']);
        self::assertSame('stale', $result['heartbeat']['status']);
        self::assertSame(180, $result['heartbeat']['freshness_seconds']);

        $heartbeat->clear();
    }

    public function test_scheduler_events_are_filtered_to_schedule_run_only(): void
    {
        $heartbeat = \Mockery::mock(SchedulerHeartbeat::class);
        $heartbeat
            ->shouldReceive('recordStart')
            ->once();

        $heartbeat
            ->shouldReceive('recordFinish')
            ->once()
            ->with(0);

        $provider = new NadiAgentServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        $this->app->instance(SchedulerHeartbeat::class, $heartbeat);

        $this->dispatchCommandEvent(CommandStarting::class, 'schedule:work');
        $this->dispatchCommandEvent(CommandFinished::class, 'schedule:work', 0);
        $this->dispatchCommandEvent(CommandStarting::class, 'queue:work');
        $this->dispatchCommandEvent(CommandFinished::class, 'queue:work', 0);
        $this->dispatchCommandEvent(CommandStarting::class, 'schedule:run');
        $this->dispatchCommandEvent(CommandFinished::class, 'schedule:run', 0);
    }

    private function dispatchCommandEvent(string $eventClass, string $command, ?int $exitCode = null): void
    {
        $event = (new ReflectionClass($eventClass))->newInstanceWithoutConstructor();
        $event->command = $command;

        if ($exitCode !== null)
        {
            $event->exitCode = $exitCode;
        }

        $this->app['events']->dispatch($event);
    }

}
