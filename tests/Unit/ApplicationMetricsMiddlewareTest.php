<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Http\Request;
use Nadi\LaravelAgent\Http\Middleware\ApplicationMetricsMiddleware;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;
use RuntimeException;

class ApplicationMetricsMiddlewareTest extends TestCase
{
    public function test_it_records_http_status_and_response_time_when_activated(): void
    {
        $activation = $this->createMock(ActivationStateReader::class);
        $activation->expects(self::once())
            ->method('allows')
            ->with('metrics')
            ->willReturn(true);

        $recorder = $this->createMock(MetricsRecorder::class);
        $recorder->expects(self::once())
            ->method('recordHttpRequest')
            ->with(404, self::callback(
                static fn (float $duration): bool => $duration >= 0
            ));

        $middleware = new ApplicationMetricsMiddleware($activation, $recorder);
        $response = $middleware->handle(
            Request::create('/missing', 'GET'),
            static fn (): Response => new Response('', 404)
        );

        self::assertSame(404, $response->getStatusCode());
    }

    public function test_it_does_not_record_when_activation_is_not_granted(): void
    {
        $activation = $this->createMock(ActivationStateReader::class);
        $activation->expects(self::once())
            ->method('allows')
            ->with('metrics')
            ->willReturn(false);

        $recorder = $this->createMock(MetricsRecorder::class);
        $recorder->expects(self::never())->method('recordHttpRequest');

        $middleware = new ApplicationMetricsMiddleware($activation, $recorder);
        $response = $middleware->handle(
            Request::create('/page', 'GET'),
            static fn (): Response => new Response('', 200)
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function test_it_records_http_exceptions_and_rethrows_them(): void
    {
        $exception = new RuntimeException('request failed');

        $activation = $this->createMock(ActivationStateReader::class);
        $activation->expects(self::once())
            ->method('allows')
            ->with('metrics')
            ->willReturn(true);

        $recorder = $this->createMock(MetricsRecorder::class);
        $recorder->expects(self::once())->method('recordException');
        $recorder->expects(self::once())
            ->method('recordHttpRequest')
            ->with(500, self::callback(
                static fn (float $duration): bool => $duration >= 0
            ));

        $middleware = new ApplicationMetricsMiddleware($activation, $recorder);

        try {
            $middleware->handle(
                Request::create('/failure', 'GET'),
                static function () use ($exception): never {
                    throw $exception;
                }
            );

            self::fail('Expected request exception to be rethrown.');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }
    }
}
