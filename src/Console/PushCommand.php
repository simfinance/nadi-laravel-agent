<?php

namespace Nadi\LaravelAgent\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Nadi\LaravelAgent\Http\Controllers\BridgeController;
use Nadi\LaravelAgent\Installer\CentralApiClient;
use Nadi\LaravelAgent\Installer\RegistrationStore;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\ApplicationLogReader;
use Nadi\LaravelAgent\Monitoring\DatabaseProbe;
use Nadi\LaravelAgent\Monitoring\FilesystemProbe;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Nadi\LaravelAgent\Monitoring\QueueWorkerInspector;
use Nadi\LaravelAgent\Monitoring\SchedulerHeartbeat;
use Throwable;

class PushCommand extends Command
{
    protected $signature = 'nadi:push';

    protected $description = 'Collect and send approved Laravel application telemetry directly to NADI Central.';

    public function handle(
        CentralApiClient $central,
        RegistrationStore $registrationStore,
        ActivationStateReader $activationState
    ): int {
        $registration = $registrationStore->load();

        if (! is_array($registration)) {
            $this->error('NADI application is not registered. Run php artisan nadi:install first.');

            return self::FAILURE;
        }

        if (Artisan::call('nadi:poll') !== self::SUCCESS) {
            $this->error('Unable to refresh the application approval state from Central.');

            return self::FAILURE;
        }

        $canSend = $activationState->allows('metrics')
            || $activationState->allows('database')
            || $activationState->allows('queue')
            || $activationState->allows('scheduler')
            || $activationState->allows('application_logs');

        if (! $canSend) {
            $this->line('Central has not approved this application. No telemetry was sent.');

            return self::SUCCESS;
        }

        $directory = $registrationStore->directory();
        $pendingPath = $directory . DIRECTORY_SEPARATOR . 'pending-batch.json';
        $sequencePath = $directory . DIRECTORY_SEPARATOR . 'sequences.json';

        try {
            if (is_file($pendingPath)) {
                $pending = json_decode(
                    (string) file_get_contents($pendingPath),
                    true,
                    32,
                    JSON_THROW_ON_ERROR
                );

                $this->deliver($central, $pending, $pendingPath, $sequencePath);
            }

            $records = $this->collectRecords(
                $registration,
                $activationState
            );

            if ($records === []) {
                $this->line('No approved application telemetry is currently available.');

                return self::SUCCESS;
            }

            $batch = [
                'protocol_version' => '1.0',
                'batch_id' => (string) Str::uuid(),
                'agent_instance_id' => $registration['agent_instance_id'],
                'sent_at' => now()->toIso8601String(),
                'records' => $records,
            ];

            $this->writeJson($pendingPath, $batch);
            $this->deliver($central, $batch, $pendingPath, $sequencePath);

            $this->info(sprintf(
                'Sent %d application telemetry record(s) directly to NADI Central.',
                count($records)
            ));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            $this->warn('Unacknowledged telemetry remains in the local pending batch for the next run.');

            return self::FAILURE;
        }
    }

    private function collectRecords(
        array $registration,
        ActivationStateReader $activationState
    ): array {
        $controller = app(BridgeController::class);
        $applicationId = $registration['application_id'];
        $records = [];
        $sequences = $this->loadSequences();

        if ($activationState->allows('metrics')) {
            $data = $controller->metrics(
                app(MetricsRecorder::class),
                app(FilesystemProbe::class)
            )->getData(true)['data'];

            $records[] = $this->record(
                'application_metrics',
                $applicationId,
                $data,
                $sequences
            );
        }

        if ($activationState->allows('database')) {
            $data = $controller->database(app(DatabaseProbe::class))->getData(true)['data'];

            $records[] = $this->record(
                'database_metrics',
                $applicationId,
                $data,
                $sequences
            );
        }

        if ($activationState->allows('queue')) {
            $data = $controller->queue(
                app(QueueWorkerInspector::class),
                app(MetricsRecorder::class)
            )->getData(true)['data'];

            $records[] = $this->record(
                'queue_metrics',
                $applicationId,
                $data,
                $sequences
            );
        }

        if ($activationState->allows('scheduler')) {
            $data = $controller->scheduler(
                app(SchedulerHeartbeat::class),
                app(MetricsRecorder::class)
            )->getData(true)['data'];

            $records[] = $this->record(
                'scheduler_metrics',
                $applicationId,
                $data,
                $sequences
            );
        }

        if ($activationState->allows('application_logs')) {
            $eventData = $controller->events(app(MetricsRecorder::class))->getData(true)['data'];

            foreach ($eventData['events'] ?? [] as $event) {
                if (! is_array($event)) {
                    continue;
                }

                $severity = strtolower((string) ($event['severity'] ?? 'info'));

                $records[] = $this->record(
                    'application_events',
                    $applicationId,
                    [
                        'timestamp' => $event['timestamp'] ?? now()->toIso8601String(),
                        'level' => in_array($severity, ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'], true)
                            ? $severity
                            : 'info',
                        'channel' => 'nadi',
                        'message' => (string) ($event['event_type'] ?? 'application_event'),
                        'context' => [
                            'event_type' => (string) ($event['event_type'] ?? 'application_event'),
                        ],
                    ],
                    $sequences
                );
            }
        }

        if ($activationState->allows('application_logs')) {
            $logData = $controller->applicationLogs(app(ApplicationLogReader::class))->getData(true)['data'];

            foreach ($logData['entries'] ?? [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $records[] = $this->record(
                    'application_logs',
                    $applicationId,
                    [
                        'timestamp' => $entry['timestamp'] ?? now()->toIso8601String(),
                        'level' => strtolower((string) ($entry['level'] ?? 'error')),
                        'channel' => 'laravel',
                        'message' => 'Application exception observed.',
                        'context' => [
                            'exception_type' => $entry['exception_type'] ?? null,
                            'fingerprint' => $entry['fingerprint'] ?? null,
                        ],
                    ],
                    $sequences
                );
            }
        }

        return array_slice($records, 0, 500);
    }

    private function record(
        string $stream,
        string $applicationId,
        array $data,
        array &$sequences
    ): array {
        $sequences[$stream] = ($sequences[$stream] ?? 0) + 1;

        return [
            'record_id' => (string) Str::uuid(),
            'stream' => $stream,
            'sequence' => $sequences[$stream],
            'observed_at' => $data['timestamp'] ?? $data['observed_at'] ?? $data['checked_at'] ?? now()->toIso8601String(),
            'collected_at' => now()->toIso8601String(),
            'application_id' => $applicationId,
            'data' => $data,
        ];
    }

    private function loadSequences(): array
    {
        $path = storage_path('app/private/nadi/sequences.json');

        if (! is_file($path) || is_link($path)) {
            return [];
        }

        $sequences = json_decode((string) file_get_contents($path), true);

        return is_array($sequences) ? $sequences : [];
    }

    private function deliver(
        CentralApiClient $central,
        array $batch,
        string $pendingPath,
        string $sequencePath
    ): void {
        $central->post('/api/v1/nadi/agent/telemetry/batches', $batch);

        $sequences = $this->loadSequences();

        foreach ($batch['records'] ?? [] as $record) {
            $stream = $record['stream'] ?? null;
            $sequence = $record['sequence'] ?? null;

            if (is_string($stream) && is_int($sequence)) {
                $sequences[$stream] = max($sequences[$stream] ?? 0, $sequence);
            }
        }

        $this->writeJson($sequencePath, $sequences);

        if (is_file($pendingPath) && ! unlink($pendingPath)) {
            throw new \RuntimeException('Central acknowledged telemetry but the local pending batch could not be cleared.');
        }
    }

    private function writeJson(string $path, array $data): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Unable to create NADI telemetry spool directory.');
        }

        if (is_link($directory) || is_link($path)) {
            throw new \RuntimeException('NADI telemetry spool path must not be a symbolic link.');
        }

        $temporaryPath = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $contents = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (file_put_contents($temporaryPath, $contents . PHP_EOL, LOCK_EX) === false) {
            throw new \RuntimeException('Unable to persist NADI telemetry state.');
        }

        chmod($temporaryPath, 0600);

        if (! rename($temporaryPath, $path)) {
            @unlink($temporaryPath);

            throw new \RuntimeException('Unable to commit NADI telemetry state.');
        }

        chmod($path, 0600);
    }
}
