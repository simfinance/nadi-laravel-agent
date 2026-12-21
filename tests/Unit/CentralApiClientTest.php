<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Support\Facades\Http;
use Nadi\LaravelAgent\Installer\CentralApiClient;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class CentralApiClientTest extends TestCase
{
    public function test_it_posts_json_to_central_over_https_without_agent_credentials(): void
    {
        config([
            'nadi-agent.central_url' => 'https://central.example.test',
        ]);

        Http::fake([
            'central.example.test/api/v1/nadi/agent/enroll' => Http::response([
                'success' => true,
                'data' => [
                    'agent_instance_id' => '123e4567-e89b-42d3-a456-426614174000',
                ],
            ], 201),
        ]);

        $response = app(CentralApiClient::class)->post(
            '/api/v1/nadi/agent/enroll',
            [
                'agent' => [
                    'agent_instance_id' => '123e4567-e89b-42d3-a456-426614174000',
                    'core_installed' => false,
                ],
            ]
        );

        self::assertTrue($response['success']);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://central.example.test/api/v1/nadi/agent/enroll'
                && $request->hasHeader('Content-Type', 'application/json')
                && ! $request->hasHeader('Authorization')
                && $request['agent']['core_installed'] === false;
        });
    }

    public function test_it_rejects_a_non_https_central_url(): void
    {
        config([
            'nadi-agent.central_url' => 'http://central.example.test',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must use HTTPS');

        app(CentralApiClient::class)->post('/api/v1/nadi/agent/enroll', []);
    }
}
