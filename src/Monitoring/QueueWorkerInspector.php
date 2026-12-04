<?php

namespace Nadi\LaravelAgent\Monitoring;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

class QueueWorkerInspector
{
    private const PROC_ROOT = '/proc';

    private string $procRoot;

    public function __construct(?string $procRoot = null)
    {
        $this->procRoot = $procRoot ?? self::PROC_ROOT;
    }

    private const MAXIMUM_PROCESSES = 4096;

    private const MAXIMUM_COMMAND_LINE_BYTES = 4096;

    private const MAXIMUM_HEARTBEAT_FILE_BYTES = 1024;

    private const DEFAULT_HEARTBEAT_STALE_SECONDS = 180;

    private const MAXIMUM_WORKER_SLEEP_SECONDS = 86400;

    private const SUPPORTED_WORKER_COMMANDS = [
        'queue:work',
        'horizon:work',
    ];

    public function collect(): array
    {
        $applicationPath = realpath(base_path());

        if (
            ! is_string($applicationPath)
            || ! is_dir($this->procRoot)
            || ! is_readable($this->procRoot)
            || $this->readProcFile($this->procRoot . '/self/cmdline') === false
        ) {
            throw new RuntimeException('Queue process inspection is unavailable.');
        }

        $processEntries = @scandir($this->procRoot);

        if (! is_array($processEntries)) {
            throw new RuntimeException('Queue process inspection is unavailable.');
        }

        $processIds = array_values(array_filter(
            $processEntries,
            static fn (string $entry): bool => preg_match('/^\\d+$/D', $entry) === 1
        ));

        if (count($processIds) > self::MAXIMUM_PROCESSES) {
            throw new RuntimeException('Queue process inspection limit was exceeded.');
        }

        $workers = [];

        foreach ($processIds as $processId) {
            $worker = $this->inspectProcess($processId, $applicationPath);

            if ($worker !== null) {
                $workers[$processId] = $worker;
            }
        }

        $heartbeatDirectory = storage_path('framework/cache/nadi/queue-heartbeats');
        $now = time();

        $fresh = 0;
        $stale = 0;
        $missing = 0;
        $latestTimestamp = null;
        $latestAge = null;

        foreach ($workers as $processId => $worker) {
            $heartbeat = $this->readHeartbeat($heartbeatDirectory, (string) $processId);

            if ($heartbeat === null) {
                $missing++;

                continue;
            }

            $ageSeconds = $now - $heartbeat['timestamp'];

            if ($latestTimestamp === null || $heartbeat['timestamp'] > $latestTimestamp) {
                $latestTimestamp = $heartbeat['timestamp'];
                $latestAge = max(0, $ageSeconds);
            }

            $staleAfter = max(
                self::DEFAULT_HEARTBEAT_STALE_SECONDS,
                ($worker['sleep_seconds'] * 2) + 30
            );

            if ($ageSeconds < -30 || $ageSeconds > $staleAfter) {
                $stale++;

                continue;
            }

            $fresh++;

        }

        $running = count($workers);
        $driver = $this->safeQueueDriver(config('queue.default'));

        if (in_array($driver, ['sync', 'null'], true)) {
            $status = 'unsupported';
            $heartbeatStatus = 'unsupported';
        } elseif ($running === 0) {
            $status = 'unknown';
            $heartbeatStatus = 'missing';
        } elseif ($fresh === $running) {
            $status = 'available';
            $heartbeatStatus = 'fresh';
        } else {
            $status = 'degraded';
            $heartbeatStatus = $stale > 0 ? 'stale' : 'missing';
        }

        return [
            'observed_at' => now()->toISOString(),
            'status' => $status,
            'driver' => $driver,
            'process_inspection' => [
                'status' => 'available',
                'source' => 'linux_procfs',
                'visibility' => 'runtime_user_visible_processes',
            ],
            'workers' => [
                'running' => $running,
                'heartbeat' => [
                    'status' => $heartbeatStatus,
                    'fresh' => $fresh,
                    'stale' => $stale,
                    'missing' => $missing,
                    'latest_at' => $latestTimestamp === null
                        ? null
                        : (new DateTimeImmutable('@' . $latestTimestamp))->format(DATE_ATOM),
                    'age_seconds' => $latestAge,
                ],
            ],
        ];
    }

    protected function readProcFile(string $path): string|false
    {
        return @file_get_contents($path);
    }

    private function inspectProcess(string $processId, string $applicationPath): ?array
    {
        $processPath = $this->procRoot . DIRECTORY_SEPARATOR . $processId;
        $commandLinePath = $processPath . DIRECTORY_SEPARATOR . 'cmdline';
        $commandLine = @file_get_contents(
            $commandLinePath,
            false,
            null,
            0,
            self::MAXIMUM_COMMAND_LINE_BYTES
        );

        if (! is_string($commandLine) || $commandLine === '') {
            return null;
        }

        $arguments = array_values(array_filter(
            explode("\0", $commandLine),
            static fn (string $argument): bool => $argument !== ''
        ));

        if (count($arguments) < 3) {
            return null;
        }

        $workingDirectory = @readlink($processPath . DIRECTORY_SEPARATOR . 'cwd');

        if (! is_string($workingDirectory) || $workingDirectory === '') {
            return null;
        }

        $expectedArtisanPath = $applicationPath . DIRECTORY_SEPARATOR . 'artisan';
        $commandIndex = null;

        for ($index = 1; $index < count($arguments) - 1; $index++) {
            $candidate = $arguments[$index];

            if (! str_starts_with($candidate, DIRECTORY_SEPARATOR)) {
                $candidate = $workingDirectory . DIRECTORY_SEPARATOR . $candidate;
            }

            $resolvedCandidate = realpath($candidate);

            if ($resolvedCandidate === $expectedArtisanPath) {
                $commandIndex = $index + 1;

                break;
            }
        }

        if (
            $commandIndex === null
            || ! in_array(
                $arguments[$commandIndex],
                self::SUPPORTED_WORKER_COMMANDS,
                true
            )
        ) {
            return null;
        }

        $processState = $this->processState($processPath);

        if ($processState === null || in_array($processState, ['Z', 'X'], true)) {
            return null;
        }

        return [
            'sleep_seconds' => $this->sleepSeconds(
                array_slice($arguments, $commandIndex + 1)
            ),
        ];
    }

    private function processState(string $processPath): ?string
    {
        $contents = @file_get_contents($processPath . DIRECTORY_SEPARATOR . 'stat');

        if (! is_string($contents) || ! preg_match('/^\d+ \(.*\) ([A-Z]) /', $contents, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function readHeartbeat(string $directory, string $processId): ?array
    {
        if (! is_dir($directory) || is_link($directory) || ! is_readable($directory)) {
            return null;
        }

        $storageRoot = realpath(storage_path());
        $heartbeatRoot = realpath($directory);

        if (
            ! is_string($storageRoot)
            || ! is_string($heartbeatRoot)
            || ! str_starts_with(
                $heartbeatRoot . DIRECTORY_SEPARATOR,
                rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            )
        ) {
            return null;
        }

        $path = $heartbeatRoot . DIRECTORY_SEPARATOR . $processId . '.json';
        clearstatcache(true, $path);
        $metadata = @lstat($path);

        if (
            ! is_array($metadata)
            || (($metadata['mode'] & 0170000) !== 0100000)
            || $metadata['size'] < 2
            || $metadata['size'] > self::MAXIMUM_HEARTBEAT_FILE_BYTES
        ) {
            return null;
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents)) {
            return null;
        }

        try {
            $payload = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (
            ! is_array($payload)
            || ($payload['pid'] ?? null) !== (int) $processId
            || ! is_string($payload['heartbeat_at'] ?? null)
        ) {
            return null;
        }

        try {
            $timestamp = (new DateTimeImmutable($payload['heartbeat_at']))->getTimestamp();
        } catch (Throwable) {
            return null;
        }

        return [
            'timestamp' => $timestamp,
        ];
    }

    private function sleepSeconds(array $arguments): int
    {
        foreach ($arguments as $index => $argument) {
            if (str_starts_with($argument, '--sleep=')) {
                $value = substr($argument, strlen('--sleep='));

                return $this->validSleepSeconds($value);
            }

            if ($argument === '--sleep' && isset($arguments[$index + 1])) {
                return $this->validSleepSeconds($arguments[$index + 1]);
            }
        }

        return 3;
    }

    private function validSleepSeconds(string $value): int
    {
        if (preg_match('/^\\d+$/D', $value) !== 1) {
            return 3;
        }

        return min((int) $value, self::MAXIMUM_WORKER_SLEEP_SECONDS);
    }

    private function safeQueueDriver(mixed $driver): string
    {
        if (! is_string($driver) || $driver === '') {
            return 'unknown';
        }

        $knownDrivers = [
            'beanstalkd',
            'database',
            'deferred',
            'failover',
            'null',
            'redis',
            'sqs',
            'sync',
        ];

        return in_array($driver, $knownDrivers, true) ? $driver : 'custom';
    }
}
