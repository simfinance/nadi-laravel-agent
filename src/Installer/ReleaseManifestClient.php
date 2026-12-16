<?php

namespace Nadi\LaravelAgent\Installer;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ReleaseManifestClient
{
    private const MAX_MANIFEST_BYTES = 1048576;

    public function fetch(): array
    {
        return $this->fetchRelease()['manifest'];
    }

    public function fetchRelease(): array
    {
        $manifestUrl = (string) config('nadi-agent.release_manifest_url');
        $parsedUrl = parse_url($manifestUrl);

        if (
            ! is_array($parsedUrl)
            || ($parsedUrl['scheme'] ?? null) !== 'https'
            || empty($parsedUrl['host'])
            || isset($parsedUrl['user'])
            || isset($parsedUrl['pass'])
        ) {
            throw new RuntimeException('NADI release manifest URL must be a valid HTTPS URL.');
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->withOptions([
                    'allow_redirects' => false,
                ])
                ->get($manifestUrl);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Unable to connect to the NADI release manifest endpoint.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'NADI release manifest request failed with HTTP ' . $response->status() . '.'
            );
        }

        $manifestJson = $response->body();

        if ($manifestJson === '' || strlen($manifestJson) > self::MAX_MANIFEST_BYTES) {
            throw new RuntimeException('NADI release manifest response is empty or too large.');
        }

        try {
            $manifest = json_decode($manifestJson, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('NADI release manifest contains invalid JSON.', 0, $exception);
        }

        if (
            ! is_array($manifest)
            || ($manifest['schema_version'] ?? null) !== 1
            || ($manifest['product'] ?? null) !== 'nadi-agent'
            || ! is_string($manifest['version'] ?? null)
            || ! preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/D', $manifest['version'])
            || ! is_array($manifest['artifacts'] ?? null)
        ) {
            throw new RuntimeException('NADI release manifest is incomplete or invalid.');
        }

        return [
            'manifest' => $manifest,
            'manifest_json' => $manifestJson,
        ];
    }

    public function selectArtifact(array $manifest, string $architecture): array
    {
        $normalizedArchitecture = match ($architecture) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => throw new RuntimeException('Unsupported Agent architecture: ' . $architecture),
        };

        $matches = array_values(array_filter(
            $manifest['artifacts'] ?? [],
            static fn (array $artifact): bool =>
                ($artifact['os'] ?? null) === 'linux'
                && ($artifact['architecture'] ?? null) === $normalizedArchitecture
        ));

        if (count($matches) !== 1) {
            throw new RuntimeException(
                'Release manifest must contain exactly one Linux ' . $normalizedArchitecture . ' artifact.'
            );
        }

        $artifact = $matches[0];
        $url = $artifact['url'] ?? null;
        $filename = $artifact['filename'] ?? null;
        $parsedUrl = is_string($url) ? parse_url($url) : false;

        if (
            ! is_string($filename)
            || ! preg_match('/^[A-Za-z0-9._-]+$/D', $filename)
            || $filename === '.'
            || $filename === '..'
            || ! is_array($parsedUrl)
            || ($parsedUrl['scheme'] ?? null) !== 'https'
            || empty($parsedUrl['host'])
            || isset($parsedUrl['user'])
            || isset($parsedUrl['pass'])
        ) {
            throw new RuntimeException('NADI Agent release artifact metadata is invalid.');
        }

        return $artifact;
    }
}
