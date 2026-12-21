<?php

namespace Nadi\LaravelAgent\Installer;

use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

class EnrollmentManifestBuilder
{
    public function __construct(
        private readonly Application $application
    ) {
    }

    public function build(): array
    {
        $applicationPath = realpath($this->application->basePath());

        if (
            $applicationPath === false
            || ! is_file($applicationPath . DIRECTORY_SEPARATOR . 'artisan')
        ) {
            throw new RuntimeException('Unable to resolve the current Laravel application path.');
        }

        $applicationName = trim((string) config('app.name'));
        $environment = trim((string) config('app.env'));
        $baseUrl = rtrim((string) config('app.url'), '/');

        if ($applicationName === '' || $environment === '') {
            throw new RuntimeException('Laravel application name and environment are required.');
        }

        $parsedUrl = parse_url($baseUrl);

        if (
            ! is_array($parsedUrl)
            || ($parsedUrl['scheme'] ?? null) !== 'https'
            || empty($parsedUrl['host'])
            || isset($parsedUrl['user'])
            || isset($parsedUrl['pass'])
        ) {
            throw new RuntimeException('Laravel application base_url must be an absolute HTTPS URL.');
        }

        $slug = strtolower(trim((string) preg_replace(
            '/[^a-zA-Z0-9]+/',
            '-',
            $applicationName
        ), '-'));
        $slug = substr($slug !== '' ? $slug : 'laravel-app', 0, 48);
        $fingerprint = substr(hash(
            'sha256',
            $baseUrl . '|' . $environment . '|' . $applicationPath
        ), 0, 16);

        return [
            'applications' => [
                [
                    'application_key' => $slug . '-' . $environment . '-' . $fingerprint,
                    'application_name' => $applicationName,
                    'environment' => $environment,
                    'framework_version' => $this->application->version(),
                    'php_version' => PHP_VERSION,
                    'base_url' => $baseUrl,
                ],
            ],
        ];
    }
}
