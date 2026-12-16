<?php

namespace Nadi\LaravelAgent\Tests\Feature;

use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\NadiAgentServiceProvider;
use Orchestra\Testbench\TestCase;

class BridgeActivationGateTest extends TestCase
{
    private string $credentialDirectory;

    private string $credentialPath;

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->app->getProviders(NadiAgentServiceProvider::class))
        {
            $provider = new NadiAgentServiceProvider($this->app);
            $provider->register();
            $provider->boot();
        }

        $this->credentialDirectory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'nadi-bridge-auth-'
            . bin2hex(random_bytes(8));

        mkdir($this->credentialDirectory, 0700, true);

        $this->credentialPath = $this->credentialDirectory
            . DIRECTORY_SEPARATOR
            . 'application-credential';

        file_put_contents($this->credentialPath, 'test-central-issued-credential');
        chmod($this->credentialPath, 0600);

        config([
            'nadi-agent.enabled' => true,
            'nadi-agent.allowed_ips' => ['127.0.0.1'],
            'nadi-agent.credential_file' => $this->credentialPath,
            'nadi-agent.activation_state_file' => null,
            'nadi-agent.activation_application_id' => null,
            'nadi-agent.activation_application_key' => null,
            'queue.default' => 'sync',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->credentialPath) && is_file($this->credentialPath))
        {
            @unlink($this->credentialPath);
        }

        if (isset($this->credentialDirectory) && is_dir($this->credentialDirectory))
        {
            @rmdir($this->credentialDirectory);
        }

        parent::tearDown();
    }

    public function test_every_bridge_monitoring_endpoint_is_blocked_without_an_active_grant(): void
    {
        foreach ([
            '/_nadi/v1/health',
            '/_nadi/v1/metrics',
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

    public function test_queue_and_scheduler_endpoints_are_reachable_only_after_their_grants_allow_them(): void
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

    private function requestBridgeEndpoint(string $path)
    {
        return $this
            ->withServerVariables([
                'REMOTE_ADDR' => '127.0.0.1',
            ])
            ->withHeaders([
                'Authorization' => 'Bearer test-central-issued-credential',
                'Accept' => 'application/json',
            ])
            ->getJson($path);
    }
}
