<?php

namespace Nadi\LaravelAgent;

use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Nadi\LaravelAgent\Console\InstallCommand;
use Nadi\LaravelAgent\Http\Middleware\ApplicationMetricsMiddleware;
use Nadi\LaravelAgent\Installer\BridgeApplicationConfiguration;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Nadi\LaravelAgent\Monitoring\QueueWorkerHeartbeat;
use Nadi\LaravelAgent\Monitoring\SchedulerHeartbeat;
use Throwable;

class NadiAgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/nadi-agent.php',
            'nadi-agent'
        );
    }

    public function boot(): void
    {
        $this->loadManagedApplicationConfiguration();

        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        $this->registerApplicationMetrics();

        $this->app['events']->listen(Looping::class, function (): void
        {
            $this->app->make(QueueWorkerHeartbeat::class)->record();
        });

        $this->app['events']->listen(WorkerStopping::class, function (): void
        {
            $this->app->make(QueueWorkerHeartbeat::class)->clear();
        });

        $this->app['events']->listen(CommandStarting::class, function (CommandStarting $event): void
        {
            if ($event->command === 'schedule:run') {
                $this->app->make(SchedulerHeartbeat::class)->recordStart();
            }
        });

        $this->app['events']->listen(CommandFinished::class, function (CommandFinished $event): void
        {
            if ($event->command === 'schedule:run') {
                $this->app->make(SchedulerHeartbeat::class)->recordFinish($event->exitCode);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
            ]);
        }
    }

    private function registerApplicationMetrics(): void
    {
        $router = $this->app['router'];
        $router->pushMiddlewareToGroup('api', ApplicationMetricsMiddleware::class);
        $router->pushMiddlewareToGroup('web', ApplicationMetricsMiddleware::class);

        $this->enableCacheEvents();

        Event::listen('Illuminate\Database\Events\QueryExecuted', function ($event): void
        {
            if (! $this->activationAllows('metrics')) {
                return;
            }

            $this->app->make(MetricsRecorder::class)
                ->recordDatabaseQuery((float) $event->time);
        });

        Event::listen('Illuminate\Cache\Events\CacheHit', function (): void
        {
            if (! $this->activationAllows('metrics')) {
                return;
            }

            $this->app->make(MetricsRecorder::class)->recordCacheHit();
        });

        Event::listen('Illuminate\Cache\Events\CacheMissed', function (): void
        {
            if (! $this->activationAllows('metrics')) {
                return;
            }

            $this->app->make(MetricsRecorder::class)->recordCacheMiss();
        });

        Event::listen('Illuminate\Http\Client\Events\ConnectionFailed', function (): void
        {
            if (! $this->activationAllows('metrics')) {
                return;
            }

            $this->app->make(MetricsRecorder::class)->recordOutboundHttpFailure();
        });

        Event::listen('Illuminate\Http\Client\Events\ResponseReceived', function ($event): void
        {
            if (
                ! $this->activationAllows('metrics')
                || ! isset($event->response)
                || ! $event->response->failed()
            ) {
                return;
            }

            $this->app->make(MetricsRecorder::class)->recordOutboundHttpFailure();
        });

        $queueStartedAt = [];

        Event::listen('Illuminate\Queue\Events\JobProcessing', function ($event) use (&$queueStartedAt): void
        {
            if (! $this->activationAllows('queue') || ! isset($event->job)) {
                return;
            }

            $queueStartedAt[spl_object_id($event->job)] = microtime(true);
        });

        Event::listen('Illuminate\Queue\Events\JobProcessed', function ($event) use (&$queueStartedAt): void
        {
            if (! $this->activationAllows('queue') || ! isset($event->job)) {
                return;
            }

            $key = spl_object_id($event->job);
            $startedAt = $queueStartedAt[$key] ?? null;
            unset($queueStartedAt[$key]);

            $duration = is_float($startedAt)
                ? round((microtime(true) - $startedAt) * 1000, 3)
                : null;

            $this->app->make(MetricsRecorder::class)
                ->recordQueueJob(false, $duration);
        });

        Event::listen('Illuminate\Queue\Events\JobFailed', function ($event) use (&$queueStartedAt): void
        {
            if (! $this->activationAllows('queue') || ! isset($event->job)) {
                return;
            }

            $key = spl_object_id($event->job);
            $startedAt = $queueStartedAt[$key] ?? null;
            unset($queueStartedAt[$key]);

            $duration = is_float($startedAt)
                ? round((microtime(true) - $startedAt) * 1000, 3)
                : null;

            $this->app->make(MetricsRecorder::class)
                ->recordQueueJob(true, $duration);
        });

        $scheduledStartedAt = [];

        Event::listen('Illuminate\Console\Events\ScheduledTaskStarting', function ($event) use (&$scheduledStartedAt): void
        {
            if (! $this->activationAllows('scheduler') || ! isset($event->task)) {
                return;
            }

            $scheduledStartedAt[spl_object_id($event->task)] = microtime(true);
        });

        Event::listen('Illuminate\Console\Events\ScheduledTaskFinished', function ($event) use (&$scheduledStartedAt): void
        {
            if (! $this->activationAllows('scheduler') || ! isset($event->task)) {
                return;
            }

            $key = spl_object_id($event->task);
            $startedAt = $scheduledStartedAt[$key] ?? null;
            unset($scheduledStartedAt[$key]);

            $duration = is_numeric($event->runtime ?? null)
                ? (float) $event->runtime * 1000
                : (is_float($startedAt)
                    ? round((microtime(true) - $startedAt) * 1000, 3)
                    : null);

            $this->app->make(MetricsRecorder::class)
                ->recordScheduledTask(false, $duration);
        });

        Event::listen('Illuminate\Console\Events\ScheduledTaskFailed', function ($event) use (&$scheduledStartedAt): void
        {
            if (! $this->activationAllows('scheduler') || ! isset($event->task)) {
                return;
            }

            $key = spl_object_id($event->task);
            $startedAt = $scheduledStartedAt[$key] ?? null;
            unset($scheduledStartedAt[$key]);

            $duration = is_float($startedAt)
                ? round((microtime(true) - $startedAt) * 1000, 3)
                : null;

            $this->app->make(MetricsRecorder::class)
                ->recordScheduledTask(true, $duration);
        });
    }

    private function enableCacheEvents(): void
    {
        $enabled = (bool) config(
            'cache.stores.' . config('cache.default') . '.events',
            false
        );

        try {
            $repository = Cache::store();

            if (method_exists($repository, 'enableEvents')) {
                $repository->enableEvents();
                $enabled = true;
            }
        } catch (Throwable) {
            // Cache event instrumentation is optional for unsupported stores.
        }

        config([
            'nadi-agent.metrics.cache_events_enabled' => $enabled,
        ]);
    }

    private function activationAllows(string $capability): bool
    {
        try {
            return $this->app
                ->make(ActivationStateReader::class)
                ->allows($capability);
        } catch (Throwable) {
            return false;
        }
    }

    private function loadManagedApplicationConfiguration(): void
    {
        config([
            'nadi-agent.enabled' => false,
            'nadi-agent.allowed_ips' => [],
            'nadi-agent.credential_file' => null,
            'nadi-agent.activation_state_file' => null,
            'nadi-agent.activation_application_id' => null,
            'nadi-agent.activation_application_key' => null,
        ]);

        try {
            $configuration = $this->app
                ->make(BridgeApplicationConfiguration::class)
                ->load(base_path());

            if ($configuration !== null) {
                $values = [];

                foreach ($configuration as $key => $value) {
                    $values['nadi-agent.' . $key] = $value;
                }

                config($values);
            }
        } catch (Throwable) {
            // Keep the Bridge disabled when managed configuration is unavailable.
        }
    }
}
