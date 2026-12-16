<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Support\Facades\App;
use Nadi\LaravelAgent\Http\Controllers\BridgeController;
use Nadi\LaravelAgent\Monitoring\FilesystemProbe;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Orchestra\Testbench\TestCase;

class BridgeControllerMetricsTest extends TestCase
{
    public function test_it_returns_a_bounded_application_metrics_envelope(): void
    {
        config([
            'nadi-agent.info.application_name' => 'NADI Test Application',
            'nadi-agent.info.environment' => 'testing',
        ]);

        $response = (new BridgeController())->metrics(
            new MetricsRecorder(),
            new FilesystemProbe()
        );
        $payload = json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(true, $payload['success']);
        self::assertArrayHasKey('timestamp', $payload['data']);
        self::assertSame('ok', $payload['data']['health']['status']);
        self::assertSame(
            $payload['data']['timestamp'],
            $payload['data']['health']['timestamp']
        );
        self::assertSame('NADI Test Application', $payload['data']['info']['application_name']);
        self::assertSame('testing', $payload['data']['info']['environment']);
        self::assertSame(PHP_VERSION, $payload['data']['info']['php_version']);
        self::assertSame(App::version(), $payload['data']['info']['laravel_version']);
        self::assertIsInt($payload['data']['metrics']['runtime']['memory_usage_bytes']);
        self::assertIsInt($payload['data']['metrics']['runtime']['memory_peak_bytes']);
        self::assertGreaterThanOrEqual(
            $payload['data']['metrics']['runtime']['memory_usage_bytes'],
            $payload['data']['metrics']['runtime']['memory_peak_bytes']
        );
        self::assertSame(PHP_VERSION, $payload['data']['metrics']['runtime']['php_version']);
        self::assertSame(
            App::version(),
            $payload['data']['metrics']['runtime']['laravel_version']
        );
        self::assertSame('available', $payload['data']['metrics']['application']['status']);
        self::assertArrayHasKey('http_requests_total', $payload['data']['metrics']['application']['metrics']);
        self::assertArrayHasKey('storage', $payload['data']['metrics']);
        self::assertSame('available', $payload['data']['metrics']['cache']['status']);
    }

    public function test_it_does_not_expose_environment_or_application_configuration_values(): void
    {
        config([
            'nadi-agent.info.application_name' => 'Public Application Name',
            'nadi-agent.info.environment' => 'production',
            'database.connections.mysql.password' => 'must-not-be-exposed',
            'services.example.secret' => 'must-also-not-be-exposed',
        ]);

        $response = (new BridgeController())->metrics(
            new MetricsRecorder(),
            new FilesystemProbe()
        );
        $body = $response->getContent();

        self::assertStringNotContainsString('must-not-be-exposed', $body);
        self::assertStringNotContainsString('must-also-not-be-exposed', $body);
        self::assertStringNotContainsString('database.connections', $body);
        self::assertStringNotContainsString('services.example', $body);
    }
}
