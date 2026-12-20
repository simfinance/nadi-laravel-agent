<?php

namespace Nadi\LaravelAgent\Tests\Feature;

use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\NadiAgentServiceProvider;
use Orchestra\Testbench\TestCase;

class BridgeActivationGateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->app->getProviders(NadiAgentServiceProvider::class))
        {
            $provider = new NadiAgentServiceProvider($this->app);
            $provider->register();
            $provider->boot();
        }

        config([
            'nadi-agent.enabled' => true,
            'nadi-agent.activation_state_file' => null,
            'nadi-agent.activation_application_id' => null,
            'nadi-agent.activation_application_key' => null,
            'queue.default' => 'sync',
        ]);
    }

    public function test_every_bridge_monitoring_endpoint_is_blocked_before_admin_approval(): void
    {
        foreach ([
            '/_nadi/v1/health',
            '/_nadi/v1/metrics',
            '/_nadi/v1/events',
            '/_nadi/v1/database',
            '/_nadi/v1/queue',
            '/_nadi/v1/scheduler',
            '/_nadi/v1/info',
            '/_nadi/v1/logs/application',
        ] as $path)
        {
            $response = $this->requestBridgeEndpoint($path);

            $response->assertStatus(403);
            $response->assertJsonPath('error.code', 'monitoring_not_active');
        }
    }

    public function test_queue_and_scheduler_endpoints_are_reachable_only_after_admin_approval(): void
    {
        $activationStateReader = $this->createMock(ActivationStateReader::class);
        $activationStateReader
            ->method('allows')
            ->willReturnCallback(
                static fn (string $capability): bool => in_array(
                    $capability,
                    ['queue', 'scheduler'],
                    true
                )
            );

        $this->app->instance(ActivationStateReader::class, $activationStateReader);

        $queueResponse = $this->requestBridgeEndpoint('/_nadi/v1/queue');
        $queueResponse->assertOk();
        $queueResponse->assertJsonPath('success', true);
        $queueResponse->assertJsonPath('data.status', 'unsupported');
        $queueResponse->assertJsonPath('data.job_metrics.status', 'available');

        $schedulerResponse = $this->requestBridgeEndpoint('/_nadi/v1/scheduler');
        $schedulerResponse->assertOk();
        $schedulerResponse->assertJsonPath('success', true);
        $schedulerResponse->assertJsonPath('data.status', 'unknown');
    }

    public function test_application_events_endpoint_is_reachable_with_application_metrics_approval(): void
    {
        $activationStateReader = $this->createMock(ActivationStateReader::class);
        $activationStateReader
            ->method('allows')
            ->willReturnCallback(
                static fn (string $capability): bool => $capability === 'application_metrics'
            );

        $this->app->instance(ActivationStateReader::class, $activationStateReader);

        $response = $this->requestBridgeEndpoint('/_nadi/v1/events');

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.status', 'available');
    }

    private function requestBridgeEndpoint(string $path)
    {
        return $this
            ->withServerVariables([
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withHeaders([
                'Accept' => 'application/json',
            ])
            ->getJson($path);
    }
}
