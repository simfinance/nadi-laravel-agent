<?php

namespace Nadi\LaravelAgent\Monitoring;

use Throwable;

class FilesystemProbe
{
    private const PROBE_BYTES = 4096;

    public function collect(): array
    {
        $directory = storage_path('framework/cache/nadi');

        if (
            ! is_dir($directory)
            && ! @mkdir($directory, 0755, true)
            && ! is_dir($directory)
        ) {
            return $this->unavailable('storage_probe_directory_unavailable');
        }

        $storageRoot = realpath(storage_path());
        $probeDirectory = realpath($directory);

        if (
            ! is_string($storageRoot)
            || ! is_string($probeDirectory)
            || is_link($directory)
            || ! str_starts_with(
                $probeDirectory . DIRECTORY_SEPARATOR,
                rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            )
        ) {
            return $this->unavailable('storage_probe_path_invalid');
        }

        $path = tempnam($probeDirectory, 'nadi-storage-probe-');

        if (! is_string($path)) {
            return $this->unavailable('storage_probe_file_create_failed');
        }

        $payload = str_repeat('n', self::PROBE_BYTES);
        $writeStartedAt = microtime(true);

        try {
            $written = file_put_contents($path, $payload, LOCK_EX);
            $writeLatency = $this->elapsedMilliseconds($writeStartedAt);

            if ($written !== self::PROBE_BYTES) {
                return $this->unavailable('storage_probe_write_failed');
            }

            $readStartedAt = microtime(true);
            $contents = file_get_contents($path);
            $readLatency = $this->elapsedMilliseconds($readStartedAt);

            if (! is_string($contents) || ! hash_equals($payload, $contents)) {
                return $this->unavailable('storage_probe_read_failed');
            }

            $totalBytes = @disk_total_space($probeDirectory);
            $freeBytes = @disk_free_space($probeDirectory);

            if (
                ! is_float($totalBytes) && ! is_int($totalBytes)
                || ! is_float($freeBytes) && ! is_int($freeBytes)
                || $totalBytes <= 0
                || $freeBytes < 0
            ) {
                return $this->unavailable('storage_disk_usage_unavailable');
            }

            $usedBytes = max(0, (int) $totalBytes - (int) $freeBytes);

            return [
                'status' => 'available',
                'disk_total_bytes' => (int) $totalBytes,
                'disk_used_bytes' => $usedBytes,
                'disk_free_bytes' => (int) $freeBytes,
                'disk_used_percent' => round(($usedBytes / $totalBytes) * 100, 2),
                'storage_write' => [
                    'status' => 'available',
                    'bytes' => self::PROBE_BYTES,
                    'latency_ms' => $writeLatency,
                ],
                'storage_read' => [
                    'status' => 'available',
                    'bytes' => self::PROBE_BYTES,
                    'latency_ms' => $readLatency,
                ],
                'checked_at' => now()->toISOString(),
            ];
        } catch (Throwable) {
            return $this->unavailable('storage_probe_failed');
        } finally {
            @unlink($path);
        }
    }

    private function unavailable(string $errorCode): array
    {
        return [
            'status' => 'unavailable',
            'error_code' => $errorCode,
            'checked_at' => now()->toISOString(),
        ];
    }

    private function elapsedMilliseconds(float $startedAt): float
    {
        return round((microtime(true) - $startedAt) * 1000, 3);
    }
}
