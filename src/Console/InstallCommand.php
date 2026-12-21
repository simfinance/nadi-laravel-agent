<?php

namespace Nadi\LaravelAgent\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Nadi\LaravelAgent\Installer\CentralApiClient;
use Nadi\LaravelAgent\Installer\EnrollmentManifestBuilder;
use Nadi\LaravelAgent\Installer\RegistrationStore;
use Throwable;

class InstallCommand extends Command
{
    protected $signature = 'nadi:install';

    protected $description = 'Register this Laravel application with NADI Central.';

    public function handle(
        CentralApiClient $central,
        EnrollmentManifestBuilder $manifestBuilder,
        RegistrationStore $registrationStore
    ): int {
        $this->info('NADI Laravel Agent installer');

        try {
            $manifest = $manifestBuilder->build();
            $hostname = gethostname() ?: 'unknown';
            $ipAddress = gethostbyname($hostname);

            if (filter_var($ipAddress, FILTER_VALIDATE_IP) === false || $ipAddress === $hostname) {
                $ipAddress = null;
            }

            $agentInstanceId = $registrationStore->agentInstanceId();
            $response = $central->post('/api/v1/nadi/agent/enroll', [
                'request_id' => (string) Str::uuid(),
                'server' => [
                    'hostname' => $hostname,
                    'ip_address' => $ipAddress,
                    'os_name' => PHP_OS_FAMILY,
                    'os_version' => php_uname('r'),
                    'architecture' => php_uname('m'),
                ],
                'agent' => [
                    'agent_instance_id' => $agentInstanceId,
                    'agent_version' => (string) config('nadi-agent.agent_version', '1.0.0'),
                    'protocol_version' => '1.0',
                    'core_installed' => false,
                ],
                'applications' => $manifest['applications'],
            ]);

            $data = $response['data'] ?? [];
            $application = collect($data['applications'] ?? [])
                ->firstWhere('application_key', $manifest['applications'][0]['application_key']);

            if (! is_array($application)) {
                throw new \RuntimeException('Central did not return the registered Laravel application.');
            }

            $registrationStore->save([
                'server_id' => $data['server_id'] ?? null,
                'agent_id' => $data['agent_id'] ?? null,
                'agent_instance_id' => $data['agent_instance_id'] ?? $agentInstanceId,
                'application_id' => $application['application_id'],
                'application_key' => $application['application_key'],
                'registered_at' => now()->toIso8601String(),
            ]);

            $this->info('Laravel application registered with NADI Central.');
            $this->line('Agent Core runtime: not installed by this package.');
            $this->line('Application approval: pending Central administrator review.');

            $pollExitCode = Artisan::call('nadi:poll');

            if ($pollExitCode !== self::SUCCESS) {
                $this->warn('Initial approval polling did not complete. Run php artisan nadi:poll after checking Central connectivity.');
            }

            $this->info('NADI Laravel Agent installation completed.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
