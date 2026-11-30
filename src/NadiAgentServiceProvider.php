<?php

namespace Nadi\LaravelAgent;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Nadi\LaravelAgent\Console\InstallCommand;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\MonitoringMetricsRecorder;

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
        $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');

        Event::listen(
            RequestHandled::class,
            static function (RequestHandled $event): void {
                if (! app(ActivationStateReader::class)->allows('metrics')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordRequest(
                    $event->request,
                    $event->response
                );
            }
        );

        Event::listen(
            MessageLogged::class,
            static function (MessageLogged $event): void {
                if (! app(ActivationStateReader::class)->allows('metrics')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordException($event);
            }
        );

        Event::listen(
            JobProcessing::class,
            static function (): void {
                if (! app(ActivationStateReader::class)->allows('queue')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordQueueActivity();
            }
        );

        Event::listen(
            JobProcessed::class,
            static function (): void {
                if (! app(ActivationStateReader::class)->allows('queue')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordQueueProcessed();
            }
        );

        Event::listen(
            JobFailed::class,
            static function (): void {
                if (! app(ActivationStateReader::class)->allows('queue')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordQueueFailed();
            }
        );

        Event::listen(
            ScheduledTaskStarting::class,
            static function (): void {
                if (! app(ActivationStateReader::class)->allows('scheduler')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordSchedulerActivity();
            }
        );

        Event::listen(
            ScheduledTaskFinished::class,
            static function (): void {
                if (! app(ActivationStateReader::class)->allows('scheduler')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordSchedulerFinished();
            }
        );

        Event::listen(
            ScheduledTaskFailed::class,
            static function (): void {
                if (! app(ActivationStateReader::class)->allows('scheduler')) {
                    return;
                }

                app(MonitoringMetricsRecorder::class)->recordSchedulerFailed();
            }
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
            ]);
        }
    }
}