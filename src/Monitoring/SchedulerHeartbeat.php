<?php

namespace Nadi\LaravelAgent\Monitoring;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

class SchedulerHeartbeat
{
    private const MAXIMUM_FILE_SIZE = 2048;

    private const FRESHNESS_SECONDS = 180;

    public function __construct(
        private readonly ActivationStateReader $activationStateReader
    ) {
    }

    public function recordStart(): void
    {
        if (! $this->activationStateReader->allows('scheduler')) {
            $this->clear();

            return;
        }

        $processId = getmypid();

        if (! is_int($processId) || $processId < 1) {
            return;
        }

        $this->writeState([
            'pid' => $processId,
            'started_at' => now()->toISOString(),
            'finished_at' => null,
            'exit_code' => null,
        ]);
    }

    public function recordFinish(int $exitCode): void
    {
        if (! $this->activationStateReader->allows('scheduler')) {
            $this->clear();

            return;
        }

        $processId = getmypid();

        if (! is_int($processId) || $processId < 1) {
            return;
        }

        $handle = $this->openStateFile(LOCK_EX, false);

        if ($handle === null) {
            return;
        }

        try {
            $state = $this->decodeState($handle);

            if (
                ! is_array($state)
                || ($state['pid'] ?? null) !== $processId
                || ! is_string($state['started_at'] ?? null)
            ) {
                return;
            }

            $state['finished_at'] = now()->toISOString();
            $state['exit_code'] = $exitCode;

            $this->storeState($handle, $state);
        } catch (Throwable) {
            // Scheduler monitoring must never interrupt scheduler execution.
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function clear(): void
    {
        $path = $this->path();
        $directory = dirname($path);
        $storageRoot = realpath(storage_path());
        $heartbeatRoot = realpath($directory);

        if (
            ! is_string($storageRoot)
            || ! is_string($heartbeatRoot)
            || is_link($directory)
            || ! str_starts_with(
                $heartbeatRoot . DIRECTORY_SEPARATOR,
                rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            )
        ) {
            return;
        }

        clearstatcache(true, $path);
        $metadata = @lstat($path);

        if (
            is_array($metadata)
            && (($metadata['mode'] & 0170000) === 0100000)
        ) {
            @unlink($path);
        }
    }

    public function collect(): array
    {
        $state = $this->readState(LOCK_SH);
        $now = time();

        if (! is_array($state)) {
            return $this->unknownState();
        }

        try {
            $startedAt = new DateTimeImmutable($state['started_at']);
            $startedTimestamp = $startedAt->getTimestamp();
        } catch (Throwable) {
            return $this->unknownState();
        }

        $latestTimestamp = $startedTimestamp;

        if (is_string($state['finished_at'] ?? null)) {
            try {
                $finishedAt = new DateTimeImmutable($state['finished_at']);
                $latestTimestamp = max($latestTimestamp, $finishedAt->getTimestamp());
            } catch (Throwable) {
                return $this->unknownState();
            }
        }

        $ageSeconds = $now - $latestTimestamp;

        if ($ageSeconds < -30) {
            return $this->unknownState();
        }

        $heartbeatStatus = $ageSeconds > self::FRESHNESS_SECONDS ? 'stale' : 'fresh';
        $lastRunStatus = ! is_int($state['exit_code'] ?? null)
            ? 'running'
            : ($state['exit_code'] === 0 ? 'completed' : 'failed');

        if ($heartbeatStatus === 'stale') {
            $status = 'unavailable';
        } elseif ($lastRunStatus === 'failed') {
            $status = 'degraded';
        } else {
            $status = 'available';
        }

        return [
            'observed_at' => now()->toISOString(),
            'status' => $status,
            'source' => 'laravel_console_command_events',
            'heartbeat' => [
                'status' => $heartbeatStatus,
                'latest_at' => (new DateTimeImmutable('@' . $latestTimestamp))->format(DATE_ATOM),
                'age_seconds' => max(0, $ageSeconds),
                'freshness_seconds' => self::FRESHNESS_SECONDS,
            ],
            'last_run' => [
                'status' => $lastRunStatus,
                'started_at' => $state['started_at'],
                'finished_at' => $state['finished_at'] ?? null,
                'exit_code' => $state['exit_code'] ?? null,
            ],
        ];
    }

    private function unknownState(): array
    {
        return [
            'observed_at' => now()->toISOString(),
            'status' => 'unknown',
            'source' => 'laravel_console_command_events',
            'heartbeat' => [
                'status' => 'missing',
                'latest_at' => null,
                'age_seconds' => null,
                'freshness_seconds' => self::FRESHNESS_SECONDS,
            ],
            'last_run' => [
                'status' => 'unknown',
                'started_at' => null,
                'finished_at' => null,
                'exit_code' => null,
            ],
        ];
    }

    private function writeState(array $state): void
    {
        $handle = $this->openStateFile(LOCK_EX, true);

        if ($handle === null) {
            return;
        }

        try {
            $this->storeState($handle, $state);
        } catch (Throwable) {
            // Scheduler monitoring must never interrupt scheduler execution.
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        @chmod($this->path(), 0644);
    }

    private function readState(int $lock): ?array
    {
        $handle = $this->openStateFile($lock, false);

        if ($handle === null) {
            return null;
        }

        try {
            return $this->decodeState($handle);
        } catch (Throwable) {
            return null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function decodeState(mixed $handle): ?array
    {
        rewind($handle);
        $contents = stream_get_contents($handle, self::MAXIMUM_FILE_SIZE + 1);

        if (
            ! is_string($contents)
            || $contents === ''
            || strlen($contents) > self::MAXIMUM_FILE_SIZE
        ) {
            return null;
        }

        $state = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);

        if (! is_array($state)) {
            return null;
        }

        $expectedKeys = ['pid', 'started_at', 'finished_at', 'exit_code'];
        $actualKeys = array_keys($state);
        sort($expectedKeys);
        sort($actualKeys);

        if (
            $actualKeys !== $expectedKeys
            || ! is_int($state['pid'] ?? null)
            || $state['pid'] < 1
            || ! is_string($state['started_at'] ?? null)
            || ! ($state['finished_at'] === null || is_string($state['finished_at']))
            || ! ($state['exit_code'] === null || is_int($state['exit_code']))
            || (($state['finished_at'] === null) !== ($state['exit_code'] === null))
        ) {
            return null;
        }

        return $state;
    }

    private function storeState(mixed $handle, array $state): void
    {
        $payload = json_encode($state, JSON_THROW_ON_ERROR);

        if (strlen($payload) > self::MAXIMUM_FILE_SIZE) {
            return;
        }

        rewind($handle);
        ftruncate($handle, 0);

        if (fwrite($handle, $payload) !== strlen($payload)) {
            return;
        }

        fflush($handle);
    }

    private function openStateFile(int $lock, bool $create): mixed
    {
        $directory = dirname($this->path());

        if ($create && ! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            return null;
        }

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

        $path = $this->path();
        clearstatcache(true, $path);
        $pathMetadata = @lstat($path);

        if (
            is_array($pathMetadata)
            && (($pathMetadata['mode'] & 0170000) !== 0100000)
        ) {
            return null;
        }

        if (! $create && ! is_array($pathMetadata)) {
            return null;
        }

        $handle = @fopen(
            $path,
            $create ? 'c+' : ($lock === LOCK_SH ? 'rb' : 'r+')
        );

        if ($handle === false) {
            return null;
        }

        $handleMetadata = fstat($handle);
        clearstatcache(true, $path);
        $currentPathMetadata = @lstat($path);

        if (
            ! is_array($handleMetadata)
            || ! is_array($currentPathMetadata)
            || (($handleMetadata['mode'] & 0170000) !== 0100000)
            || (($currentPathMetadata['mode'] & 0170000) !== 0100000)
            || $handleMetadata['dev'] !== $currentPathMetadata['dev']
            || $handleMetadata['ino'] !== $currentPathMetadata['ino']
            || $handleMetadata['size'] > self::MAXIMUM_FILE_SIZE
            || ! flock($handle, $lock)
        ) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function path(): string
    {
        return storage_path('framework/cache/nadi/scheduler-heartbeat.json');
    }
}
