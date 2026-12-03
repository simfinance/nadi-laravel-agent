<?php

namespace Nadi\LaravelAgent;

use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\ServiceProvider;
use Nadi\LaravelAgent\Console\InstallCommand;
use Nadi\LaravelAgent\Installer\BridgeApplicationConfiguration;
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

        $this->app['events']->listen(Looping::class, function (): void {
            $this->app->make(QueueWorkerHeartbeat::class)->record();
        });

        $this->app['events']->listen(WorkerStopping::class, function (): void {
            $this->app->make(QueueWorkerHeartbeat::class)->clear();
        });

        $this->app['events']->listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'schedule:run') {
                $this->app->make(SchedulerHeartbeat::class)->recordStart();
            }
        });

        $this->app['events']->listen(CommandFinished::class, function (CommandFinished $event): void {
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
