<?php

namespace Nadi\LaravelAgent\Console;

use Illuminate\Console\Command;
use Nadi\LaravelAgent\Installer\EnrollmentManifestBuilder;
use Nadi\LaravelAgent\Installer\HostBootstrapBundleDownloader;
use Nadi\LaravelAgent\Installer\Preflight;
use Nadi\LaravelAgent\Installer\PrivilegedProvisioner;
use Nadi\LaravelAgent\Installer\ReleaseArtifactDownloader;
use Nadi\LaravelAgent\Installer\ReleaseManifestClient;
use RuntimeException;
use Throwable;

class InstallCommand extends Command
{
    protected $signature = 'nadi:install';

    protected $description = 'Install and configure NADI Laravel Bridge and server Agent.';

    public function handle(
        Preflight $preflight,
        ReleaseManifestClient $releaseManifestClient,
        ReleaseArtifactDownloader $artifactDownloader,
        EnrollmentManifestBuilder $manifestBuilder,
        HostBootstrapBundleDownloader $hostBootstrapDownloader,
        PrivilegedProvisioner $provisioner
    ): int {
        $this->info('NADI Agent installer');

        try {
            $applicationManifest = $manifestBuilder->build();
            $applicationTargets = $manifestBuilder->buildTargets();

            $result = $preflight->inspect(
                base_path(),
                $applicationTargets
            );
            $preflight->assertSupported($result);

            // Validate the trusted root-owned provisioning boundary before prompting
            // for Central details or downloading an Agent release.
            $provisioner->assertAvailable();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $centralSourceIps = (array) config('nadi-agent.central_source_ips', []);

        $centralSourceIps = array_values(array_unique(array_filter(
            array_map('trim', $centralSourceIps),
            static fn (string $address): bool => $address !== ''
        )));

        if (
            $centralSourceIps === []
            || count($centralSourceIps) > 16
            || count(array_filter(
                $centralSourceIps,
                static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) === false
            )) > 0
        ) {
            $this->error('Central source IPs are not configured with valid infrastructure-verified values. Configure the approved source IPs in the application deployment configuration before running NADI installation.');

            return self::FAILURE;
        }

        foreach ($result['checks'] as $name => $passed) {
            $this->line(sprintf(
                '%s %s',
                $passed ? '<fg=green>PASS</>' : '<fg=red>FAIL</>',
                $name
            ));
        }

        try {
            $signedRelease = $releaseManifestClient->fetchSigned();
            $manifest = $signedRelease['manifest'];
            $artifact = $releaseManifestClient->selectArtifact(
                $manifest,
                $result['architecture']
            );

            $stagingRoot = storage_path('app/private/nadi/releases/staging');
            $stagingDirectory = $stagingRoot . DIRECTORY_SEPARATOR . $manifest['version'];

            if (is_link($stagingRoot) || is_link($stagingDirectory)) {
                throw new RuntimeException('Agent release staging path must not contain a symbolic link.');
            }

            if (! is_dir($stagingDirectory) && ! mkdir($stagingDirectory, 0700, true) && ! is_dir($stagingDirectory)) {
                throw new RuntimeException('Unable to create the private Agent release staging directory.');
            }

            $storageRoot = realpath(storage_path('app'));
            $resolvedStagingDirectory = realpath($stagingDirectory);

            if (
                $storageRoot === false
                || $resolvedStagingDirectory === false
                || ! str_starts_with($resolvedStagingDirectory, $storageRoot . DIRECTORY_SEPARATOR)
            ) {
                throw new RuntimeException('Agent release staging directory is outside private application storage.');
            }

            if (! chmod($stagingDirectory, 0700)) {
                throw new RuntimeException('Unable to secure the private Agent release staging directory permissions.');
            }

            $binaryPath = $artifactDownloader->download(
                $artifact,
                $stagingDirectory
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            $this->warn('No Agent binary was executed, no enrollment was submitted, and no monitoring was started.');

            return self::FAILURE;
        }

        $this->line('<fg=green>PASS</> release_manifest_signature');
        $this->line('<fg=green>PASS</> agent_artifact_sha256');
        $this->info(sprintf(
            'Agent %s verified and staged at %s.',
            $manifest['version'],
            $binaryPath
        ));

        try {
            $hostBootstrapBundle = $hostBootstrapDownloader->download(
                $manifest,
                $result['architecture'],
                $stagingDirectory
            );

            $this->line('<fg=green>PASS</> host_bootstrap_artifact_digests');

            $provisioned = $provisioner->installAgent(
                $signedRelease,
                $binaryPath,
                $hostBootstrapBundle,
                $applicationManifest,
                $applicationTargets,
                $result['php_fpm_identities'],
                $centralSourceIps,
                fn (): string => (string) $this->secret('Enter the one-time NADI enrollment token')
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            $this->warn('Do not enable monitoring manually. Verify the provisioning helper and rollback state before retrying.');

            return self::FAILURE;
        }

        $this->line('<fg=green>PASS</> privileged_agent_provisioning');
        $this->line('<fg=green>PASS</> agent_enrollment');
        $this->info(sprintf(
            'NADI Agent %s enrolled with %d application(s). Control Poll is enabled; monitoring remains subject to Central approval and a valid acknowledged Activation Grant.',
            $provisioned['agent_version'],
            $provisioned['application_count']
        ));

        return self::SUCCESS;
    }
}
