<?php

namespace Nadi\LaravelAgent\Installer;

use Illuminate\Support\Str;
use RuntimeException;

class RegistrationStore
{
    public function __construct(
        private readonly ?string $directory = null
    ) {
    }

    public function load(): ?array
    {
        $path = $this->path();

        if (! is_file($path) || is_link($path) || ! is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if (! is_string($contents) || $contents === '' || strlen($contents) > 16384) {
            return null;
        }

        try {
            $registration = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (
            ! is_array($registration)
            || ! is_string($registration['agent_instance_id'] ?? null)
            || ! is_string($registration['application_id'] ?? null)
            || ! is_string($registration['application_key'] ?? null)
        ) {
            return null;
        }

        return $registration;
    }

    public function save(array $registration): void
    {
        $agentInstanceId = $registration['agent_instance_id'] ?? null;
        $applicationId = $registration['application_id'] ?? null;
        $applicationKey = $registration['application_key'] ?? null;

        if (
            ! is_string($agentInstanceId)
            || ! Str::isUuid($agentInstanceId)
            || ! is_string($applicationId)
            || ! Str::isUuid($applicationId)
            || ! is_string($applicationKey)
            || $applicationKey === ''
        ) {
            throw new RuntimeException('Central registration response is incomplete.');
        }

        $directory = $this->directory();
        $path = $this->path();
        $temporaryPath = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create NADI local state directory.');
        }

        if (is_link($directory) || is_link($path)) {
            throw new RuntimeException('NADI local state path must not be a symbolic link.');
        }

        $contents = json_encode($registration, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (file_put_contents($temporaryPath, $contents . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write NADI registration state.');
        }

        chmod($temporaryPath, 0600);

        if (! rename($temporaryPath, $path)) {
            @unlink($temporaryPath);

            throw new RuntimeException('Unable to store NADI registration state.');
        }

        chmod($path, 0600);
    }

    public function agentInstanceId(): string
    {
        $registration = $this->load();

        if (is_array($registration)) {
            return $registration['agent_instance_id'];
        }

        $directory = $this->directory();
        $identityPath = $directory . DIRECTORY_SEPARATOR . 'agent-instance-id';

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create NADI local state directory.');
        }

        if (is_link($directory) || is_link($identityPath)) {
            throw new RuntimeException('NADI agent identity path must not be a symbolic link.');
        }

        if (is_file($identityPath)) {
            $identity = trim((string) file_get_contents($identityPath));

            if (Str::isUuid($identity)) {
                return $identity;
            }

            throw new RuntimeException('Stored NADI agent instance identifier is invalid.');
        }

        $identity = (string) Str::uuid();

        if (file_put_contents($identityPath, $identity . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Unable to persist NADI agent instance identifier.');
        }

        chmod($identityPath, 0600);

        return $identity;
    }

    public function path(): string
    {
        return $this->directory() . DIRECTORY_SEPARATOR . 'registration.json';
    }

    public function directory(): string
    {
        return $this->directory
            ?? storage_path('app/private/nadi');
    }
}
