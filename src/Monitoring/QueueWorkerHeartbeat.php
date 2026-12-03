<?php

namespace Nadi\LaravelAgent\Monitoring;

use Throwable;

class QueueWorkerHeartbeat
{
    private const MINIMUM_WRITE_INTERVAL_SECONDS = 15;

    private static array $lastWrittenAt = [];

    public function __construct(
        private readonly ActivationStateReader $activationStateReader
    ) {
    }

    public function clear(): void
    {
        $processId = getmypid();

        if (! is_int($processId) || $processId < 1) {
            return;
        }

        $heartbeatPath = storage_path(
            'framework/cache/nadi/queue-heartbeats/' . $processId . '.json'
        );

        $directory = dirname($heartbeatPath);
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

        clearstatcache(true, $heartbeatPath);
        $metadata = @lstat($heartbeatPath);

        if (
            is_array($metadata)
            && (($metadata['mode'] & 0170000) === 0100000)
        ) {
            @unlink($heartbeatPath);
        }

        unset(self::$lastWrittenAt[$processId]);
    }

    public function record(): void
    {
        $processId = getmypid();

        if (! is_int($processId) || $processId < 1) {
            return;
        }

        if (! $this->activationStateReader->allows('queue')) {
            $this->clear();

            return;
        }

        $now = time();

        if (
            isset(self::$lastWrittenAt[$processId])
            && ($now - self::$lastWrittenAt[$processId]) < self::MINIMUM_WRITE_INTERVAL_SECONDS
        ) {
            return;
        }

        try {
            $directory = storage_path('framework/cache/nadi/queue-heartbeats');

            if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
                return;
            }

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
                || ! is_writable($heartbeatRoot)
            ) {
                return;
            }

            $payload = json_encode([
                'pid' => $processId,
                'heartbeat_at' => now()->toISOString(),
            ], JSON_THROW_ON_ERROR);

            $temporaryPath = $heartbeatRoot
                . DIRECTORY_SEPARATOR
                . '.'
                . $processId
                . '.'
                . bin2hex(random_bytes(8))
                . '.tmp';

            $handle = @fopen($temporaryPath, 'x');

            if ($handle === false) {
                return;
            }

            try {
                if (! flock($handle, LOCK_EX)) {
                    return;
                }

                if (fwrite($handle, $payload) !== strlen($payload)) {
                    return;
                }

                fflush($handle);
            } finally {
                fclose($handle);
            }

            @chmod($temporaryPath, 0644);

            $heartbeatPath = $heartbeatRoot
                . DIRECTORY_SEPARATOR
                . $processId
                . '.json';

            if (! @rename($temporaryPath, $heartbeatPath)) {
                @unlink($temporaryPath);

                return;
            }

            self::$lastWrittenAt[$processId] = $now;
        } catch (Throwable) {
            // Heartbeat collection must never interrupt queue job execution.
        }
    }
}
