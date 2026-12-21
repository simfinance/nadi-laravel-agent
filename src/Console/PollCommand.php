<?php

namespace Nadi\LaravelAgent\Console;

use Illuminate\Console\Command;
use Nadi\LaravelAgent\Installer\CentralApiClient;
use Nadi\LaravelAgent\Installer\RegistrationStore;
use RuntimeException;
use Throwable;

class PollCommand extends Command
{
    protected $signature = 'nadi:poll';

    protected $description = 'Refresh Laravel application approval state from NADI Central.';

    public function handle(
        CentralApiClient $central,
        RegistrationStore $registrationStore
    ): int {
        $registration = $registrationStore->load();

        if (! is_array($registration)) {
            $this->error('NADI application is not registered. Run php artisan nadi:install first.');

            return self::FAILURE;
        }

        try {
            $response = $central->post('/api/v1/nadi/agent/control/poll', [
                'agent_instance_id' => $registration['agent_instance_id'],
            ]);

            $data = $response['data'] ?? [];
            $application = collect($data['applications'] ?? [])
                ->firstWhere('application_id', $registration['application_id']);

            if (! is_array($application)) {
                throw new RuntimeException('Central did not return this Laravel application registration.');
            }

            $enabled = ($application['monitoring_enabled'] ?? false) === true;
            $logsEnabled = ($data['telemetry']['logs_enabled'] ?? false) === true;
            $capabilities = $enabled
                ? [
                    'application_metrics',
                    'database_monitoring',
                    'queue_monitoring',
                    'scheduler_monitoring',
                ]
                : [];

            if ($enabled && $logsEnabled) {
                $capabilities[] = 'application_logs';
            }

            $state = [
                'application_id' => $registration['application_id'],
                'application_key' => $registration['application_key'],
                'monitoring_enabled' => $enabled,
                'capabilities' => $capabilities,
                'observed_at' => now()->toIso8601String(),
                'valid_until' => now()->addSeconds(120)->toIso8601String(),
            ];

            $path = storage_path('app/private/nadi/control-state.json');
            $directory = dirname($path);

            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new RuntimeException('Unable to create NADI control state directory.');
            }

            if (is_link($directory) || is_link($path)) {
                throw new RuntimeException('NADI control state path must not be a symbolic link.');
            }

            file_put_contents(
                $path,
                json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL,
                LOCK_EX
            );
            chmod($path, 0600);

            if (! $enabled) {
                $this->warn('Central has not approved this Laravel application. Telemetry remains disabled.');

                return self::SUCCESS;
            }

            $this->info('Laravel application approval is active.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
