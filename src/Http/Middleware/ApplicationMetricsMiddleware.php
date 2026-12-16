<?php

namespace Nadi\LaravelAgent\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ApplicationMetricsMiddleware
{
    public function __construct(
        private readonly ActivationStateReader $activationStateReader,
        private readonly MetricsRecorder $metricsRecorder
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $prefix = trim((string) config('nadi-agent.route.prefix', '_nadi/v1'), '/');

        if (
            ! $this->activationStateReader->allows('metrics')
            || $request->is($prefix)
            || $request->is($prefix . '/*')
        ) {
            return $next($request);
        }

        $startedAt = microtime(true);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->metricsRecorder->recordException();
            $this->metricsRecorder->recordHttpRequest(
                500,
                $this->elapsedMilliseconds($startedAt)
            );

            throw $exception;
        }

        $this->metricsRecorder->recordHttpRequest(
            $response->getStatusCode(),
            $this->elapsedMilliseconds($startedAt)
        );

        return $response;
    }

    private function elapsedMilliseconds(float $startedAt): float
    {
        return round((microtime(true) - $startedAt) * 1000, 3);
    }
}
