<?php

namespace Nadi\LaravelAgent\Installer;

use RuntimeException;

class HostBootstrapBundleDownloader
{
    public function __construct(
        private ReleaseArtifactDownloader $artifactDownloader
    ) {
    }

    public function download(
        array $manifest,
        string $architecture,
        string $stagingDirectory
    ): array {
        $bootstrap = $manifest['host_bootstrap'] ?? null;

        if (
            ! is_array($bootstrap)
            || ! is_array($bootstrap['artifacts'] ?? null)
            || ! array_is_list($bootstrap['artifacts'])
            || ! is_array($bootstrap['keyring'] ?? null)
            || ! is_array($bootstrap['source'] ?? null)
        ) {
            throw new RuntimeException('Central release manifest does not contain a complete signed host bootstrap bundle.');
        }

        $normalizedArchitecture = match ($architecture) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => throw new RuntimeException('Unsupported host bootstrap architecture.'),
        };

        $matches = array_values(array_filter(
            $bootstrap['artifacts'],
            static fn (array $artifact): bool =>
                ($artifact['os'] ?? null) === 'linux'
                && ($artifact['architecture'] ?? null) === $normalizedArchitecture
        ));

        if (count($matches) !== 1) {
            throw new RuntimeException('Signed host bootstrap manifest must contain exactly one matching architecture artifact.');
        }

        $binaryPath = $this->artifactDownloader->download(
            $matches[0],
            $stagingDirectory
        );
        $keyringPath = $this->artifactDownloader->download(
            $bootstrap['keyring'],
            $stagingDirectory
        );
        $sourcePath = $this->artifactDownloader->download(
            $bootstrap['source'],
            $stagingDirectory
        );

        return [
            'binary_path' => $binaryPath,
            'binary_sha256' => $matches[0]['sha256'],
            'keyring_path' => $keyringPath,
            'keyring_sha256' => $bootstrap['keyring']['sha256'],
            'source_path' => $sourcePath,
            'source_sha256' => $bootstrap['source']['sha256'],
            'architecture' => $normalizedArchitecture,
        ];
    }
}
