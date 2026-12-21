<?php

namespace Nadi\LaravelAgent\Monitoring;

use DateTimeImmutable;
use Throwable;

class ActivationStateReader
{
    private const MAXIMUM_FILE_SIZE = 16384;

    private const MAXIMUM_STATE_AGE = 180;

    private const CAPABILITY_ENDPOINTS = [
        'application_metrics' => ['health', 'metrics', 'info', 'application_metrics'],
        'database_monitoring' => ['database'],
        'queue_monitoring' => ['queue'],
        'scheduler_monitoring' => ['scheduler'],
        'application_logs' => ['application_logs'],
    ];

    public function allows(string $capability): bool
    {
        $path = config('nadi-agent.activation_state_file');
        $applicationId = config('nadi-agent.activation_application_id');
        $applicationKey = config('nadi-agent.activation_application_key');

        if (
            ! is_string($path)
            || $path === ''
            || ! is_string($applicationId)
            || $applicationId === ''
            || ! is_string($applicationKey)
            || $applicationKey === ''
        ) {
            return false;
        }

        try {
            $state = $this->readState($path);

            return $this->isValidState(
                $state,
                $applicationId,
                $applicationKey,
                $capability
            );
        } catch (Throwable) {
            return false;
        }
    }

    private function readState(string $path): array
    {
        if (
            ! str_starts_with($path, DIRECTORY_SEPARATOR)
            || str_contains($path, DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR)
            || is_link($path)
            || ! is_file($path)
            || ! is_readable($path)
        ) {
            throw new \RuntimeException('NADI control state file is unavailable.');
        }

        $metadata = lstat($path);

        if (
            ! is_array($metadata)
            || (($metadata['mode'] & 0170000) !== 0100000)
            || $metadata['size'] < 2
            || $metadata['size'] > self::MAXIMUM_FILE_SIZE
        ) {
            throw new \RuntimeException('NADI control state file metadata is invalid.');
        }

        $contents = file_get_contents($path);

        if (! is_string($contents) || strlen($contents) > self::MAXIMUM_FILE_SIZE) {
            throw new \RuntimeException('NADI control state file is too large.');
        }

        $state = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);

        if (! is_array($state) || array_is_list($state)) {
            throw new \RuntimeException('NADI control state document is invalid.');
        }

        return $state;
    }

    private function isValidState(
        array $state,
        string $applicationId,
        string $applicationKey,
        string $capability
    ): bool {
        $capabilities = $state['capabilities'] ?? null;

        if (
            ($state['application_id'] ?? null) !== $applicationId
            || ($state['application_key'] ?? null) !== $applicationKey
            || ($state['monitoring_enabled'] ?? null) !== true
            || ! is_array($capabilities)
            || ! array_is_list($capabilities)
            || ! in_array($capability, ['health', 'metrics', 'application_metrics', 'database', 'queue', 'scheduler', 'info', 'application_logs'], true)
        ) {
            return false;
        }

        $allowed = false;

        foreach ($capabilities as $approvedCapability) {
            if (! is_string($approvedCapability)) {
                return false;
            }

            $endpoints = self::CAPABILITY_ENDPOINTS[$approvedCapability] ?? [];

            if (in_array($capability, $endpoints, true)) {
                $allowed = true;
            }
        }

        if (! $allowed) {
            return false;
        }

        try {
            $observedAt = new DateTimeImmutable((string) ($state['observed_at'] ?? ''));
            $validUntil = new DateTimeImmutable((string) ($state['valid_until'] ?? ''));
        } catch (Throwable) {
            return false;
        }

        $now = time();

        return $observedAt->getTimestamp() <= $now + 30
            && $validUntil->getTimestamp() > $now
            && $validUntil->getTimestamp() - $observedAt->getTimestamp() <= self::MAXIMUM_STATE_AGE;
    }
}
