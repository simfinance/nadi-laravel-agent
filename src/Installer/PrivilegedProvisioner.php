<?php

namespace Nadi\LaravelAgent\Installer;

use JsonException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class PrivilegedProvisioner
{
    private const SUDO_PATH = '/usr/bin/sudo';

    private const HELPER_PATH = '/usr/libexec/nadi/nadi-provision';

    private const BOOTSTRAP_PATH = '/usr/libexec/nadi/nadi-apt-bootstrap';

    private const BOOTSTRAP_PACKAGE_NAME = 'nadi-provision-helper';

    private const MAXIMUM_BOOTSTRAP_REQUEST_BYTES = 100663296;

    private const MAXIMUM_BOOTSTRAP_BINARY_BYTES = 67108864;

    private const MAXIMUM_BOOTSTRAP_KEYRING_BYTES = 1048576;

    private const MAXIMUM_BOOTSTRAP_SOURCE_BYTES = 16384;

    private const MAXIMUM_REQUEST_BYTES = 65536;

    private const MAXIMUM_RESPONSE_BYTES = 4096;

    public function __construct(
        private readonly string $helperPath = self::HELPER_PATH,
        private readonly string $sudoPath = self::SUDO_PATH,
        private readonly ?int $effectiveUid = null,
        private readonly string $bootstrapPath = self::BOOTSTRAP_PATH
    ) {
    }

    public function assertAvailable(): void
    {
        $this->assertDeploymentUser();
        $this->trustedSudoPath();
    }

    private function assertDeploymentUser(): void
    {
        if ($this->effectiveUid === null && ! function_exists('posix_geteuid')) {
            throw new RuntimeException('The POSIX extension is required to verify the NADI installer user. Run Artisan as a non-root deployment user.');
        }

        if ($this->isRunningAsRoot()) {
            throw new RuntimeException('Do not run php artisan nadi:install as root. Run it as the application deployment user with the exact NADI helper sudo authorization.');
        }
    }

    private function isRunningAsRoot(): bool
    {
        $uid = $this->effectiveUid;

        if ($uid === null && function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
        }

        return $uid === 0;
    }

    private function sudoAuthorizationCommand(bool $interactive): array
    {
        $this->assertDeploymentUser();

        $command = [
            $this->trustedSudoPath(),
        ];

        if (! $interactive) {
            $command[] = '-n';
        }

        $command[] = '-v';

        return $command;
    }

    private function authorizePrivilegedAccess(): void
    {
        $interactive = function_exists('stream_isatty')
            && defined('STDIN')
            && defined('STDOUT')
            && defined('STDERR')
            && stream_isatty(STDIN)
            && stream_isatty(STDOUT)
            && stream_isatty(STDERR);

        $process = new Process($this->sudoAuthorizationCommand($interactive));
        $process->setTimeout(120);
        $process->setEnv([
            'NADI_ENROLLMENT_TOKEN' => false,
            'NADI_AGENT_TOKEN' => false,
        ]);

        if ($interactive) {
            $process->setTty(true);
        }

        try {
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Unable to obtain system-provisioning authorization. Run php artisan nadi:install from an interactive terminal using an account authorized by the host administrator. No provisioning or enrollment was attempted.',
                0,
                $exception
            );
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException(
                'System-provisioning authorization was denied or unavailable. Use an account with host-approved sudo access and rerun php artisan nadi:install. No provisioning or enrollment was attempted.'
            );
        }
    }

    private function invocationCommand(): array
    {
        $this->assertDeploymentUser();

        return [
            $this->trustedSudoPath(),
            '-n',
            '--',
            $this->helperPath,
            '--request-stdin',
        ];
    }

    private function bootstrapInvocationCommand(): array
    {
        $this->assertDeploymentUser();

        return [
            $this->trustedSudoPath(),
            '-n',
            '--',
            $this->bootstrapPath,
            '--request-stdin',
        ];
    }

    public function installAgent(
        array $signedRelease,
        string $artifactPath,
        array $hostBootstrapBundle,
        array $applicationManifest,
        array $applicationTargets,
        array $runtimeIdentities,
        array $centralSourceIps,
        callable $enrollmentTokenProvider
    ): array {
        $this->assertAvailable();
        $this->authorizePrivilegedAccess();

        $manifestJson = $signedRelease['manifest_json'] ?? null;
        $signature = $signedRelease['signature'] ?? null;

        if (
            ! is_string($manifestJson)
            || $manifestJson === ''
            || ! is_string($signature)
            || $signature === ''
        ) {
            throw new RuntimeException('Verified signed release material is incomplete.');
        }

        $manifestApplications = $applicationManifest['applications'] ?? null;

        if (
            ! is_array($manifestApplications)
            || ! array_is_list($manifestApplications)
            || count($manifestApplications) < 1
            || count($manifestApplications) > 20
            || count($applicationTargets) !== count($manifestApplications)
            || count($runtimeIdentities) !== count($manifestApplications)
        ) {
            throw new RuntimeException('One Agent enrollment must contain 1 to 20 complete application mappings.');
        }

        $identityByKey = [];
        $seenUIDs = [];
        $seenGIDs = [];

        foreach ($runtimeIdentities as $identity) {
            if (
                ! is_array($identity)
                || ! is_string($identity['application_key'] ?? null)
                || ! is_int($identity['uid'] ?? null)
                || ! is_int($identity['gid'] ?? null)
                || $identity['uid'] < 1
                || $identity['gid'] < 1
            ) {
                throw new RuntimeException('A verified non-root PHP-FPM identity is missing for an application.');
            }

            $key = $identity['application_key'];

            if (
                isset($identityByKey[$key])
                || isset($seenUIDs[$identity['uid']])
                || isset($seenGIDs[$identity['gid']])
            ) {
                throw new RuntimeException('Application runtime identities must have unique application keys, UIDs, and GIDs for per-application configuration isolation.');
            }

            $identityByKey[$key] = $identity;
            $seenUIDs[$identity['uid']] = true;
            $seenGIDs[$identity['gid']] = true;
        }

        $manifestByKey = [];

        foreach ($manifestApplications as $application) {
            if (! is_array($application) || ! is_string($application['application_key'] ?? null)) {
                throw new RuntimeException('Enrollment manifest contains an invalid application identity.');
            }

            $key = $application['application_key'];

            if (isset($manifestByKey[$key])) {
                throw new RuntimeException('Enrollment manifest contains duplicate application keys.');
            }

            $manifestByKey[$key] = $application;
        }

        $applicationRequests = [];
        $resolvedPaths = [];
        $seenTargetKeys = [];

        foreach ($applicationTargets as $target) {
            if (
                ! is_array($target)
                || ! is_string($target['application_key'] ?? null)
                || ! is_string($target['base_path'] ?? null)
            ) {
                throw new RuntimeException('Application provisioning target is invalid.');
            }

            $key = $target['application_key'];
            $identity = $identityByKey[$key] ?? null;

            if (
                isset($seenTargetKeys[$key])
                || ! isset($manifestByKey[$key])
                || ! is_array($identity)
                || ($identity['base_path'] ?? null) !== $target['base_path']
            ) {
                throw new RuntimeException('Application target does not uniquely match the enrollment manifest and PHP-FPM identity.');
            }

            $seenTargetKeys[$key] = true;

            $resolvedPath = realpath($target['base_path']);

            if (
                $resolvedPath === false
                || $resolvedPath !== $target['base_path']
                || is_link($target['base_path'])
                || ! is_file($resolvedPath . DIRECTORY_SEPARATOR . 'artisan')
                || is_link($resolvedPath . DIRECTORY_SEPARATOR . 'artisan')
            ) {
                throw new RuntimeException('Laravel application path is unsafe or not canonical.');
            }

            foreach ($resolvedPaths as $existingPath) {
                if (
                    $resolvedPath === $existingPath
                    || str_starts_with($resolvedPath, $existingPath . DIRECTORY_SEPARATOR)
                    || str_starts_with($existingPath, $resolvedPath . DIRECTORY_SEPARATOR)
                ) {
                    throw new RuntimeException('Laravel application paths must not overlap.');
                }
            }

            $resolvedPaths[] = $resolvedPath;
            $applicationRequests[] = [
                'application_key' => $key,
                'base_path' => $resolvedPath,
                'runtime_uid' => $identity['uid'],
                'runtime_gid' => $identity['gid'],
            ];
        }

        if (count($applicationRequests) !== count($manifestByKey)) {
            throw new RuntimeException('Every enrollment application must have exactly one local provisioning target.');
        }

        $resolvedArtifactPath = realpath($artifactPath);
        $stagingRoot = realpath(storage_path('app/private/nadi/releases/staging'));

        if (
            $resolvedArtifactPath === false
            || $stagingRoot === false
            || ! is_file($resolvedArtifactPath)
            || is_link($artifactPath)
            || ! str_starts_with(
                $resolvedArtifactPath,
                $stagingRoot . DIRECTORY_SEPARATOR
            )
        ) {
            throw new RuntimeException('Agent artifact staging path is unsafe.');
        }

        $releasePayload = [
            'manifest_base64' => base64_encode($manifestJson),
            'signature_base64' => $signature,
            'artifact_path' => $resolvedArtifactPath,
        ];
        $enrollmentManifestBase64 = base64_encode(
            json_encode(
                $applicationManifest,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            )
        );
        $enrollmentToken = null;
        $enrollmentPayload = null;

        $this->assertCentralSourceIps($centralSourceIps);

        try {
            $this->bootstrapHelper($signedRelease, $hostBootstrapBundle);
            $this->assertTrustedExecutable($this->helperPath, 'NADI provisioning helper');

            $installed = $this->invokeOperation([
                'protocol_version' => 1,
                'operation' => 'install_agent',
                'release' => $releasePayload,
                'applications' => $applicationRequests,
                'central_source_ips' => $centralSourceIps,
            ]);

            $freshInstall = $installed['phase'] === 'installed'
                && $installed['enrollment_status'] === 'not_started'
                && $installed['retry_safe'];

            $verifiedExistingEnrollment = $installed['phase'] === 'enrolled'
                && $installed['enrollment_status'] === 'registered'
                && ! $installed['retry_safe'];

            if (! $freshInstall && ! $verifiedExistingEnrollment) {
                throw new RuntimeException('NADI install_agent operation returned an inconsistent outcome.');
            }

            if ($freshInstall) {
                $enrollmentToken = $enrollmentTokenProvider();

                if (
                    ! is_string($enrollmentToken)
                    || ! preg_match('/^nadi_enroll_[a-f0-9]{64}$/D', $enrollmentToken)
                ) {
                    throw new RuntimeException('A valid one-time NADI enrollment token is required.');
                }

                $enrollmentPayload = [
                    'manifest_base64' => $enrollmentManifestBase64,
                    'token' => $enrollmentToken,
                ];

                $enrolled = $this->invokeOperation([
                    'protocol_version' => 1,
                    'operation' => 'enroll_agent',
                    'enrollment' => $enrollmentPayload,
                ]);

                if (
                    $enrolled['phase'] !== 'enrolled'
                    || $enrolled['enrollment_status'] !== 'registered'
                    || $enrolled['retry_safe']
                ) {
                    throw new RuntimeException('NADI enroll_agent operation returned an inconsistent outcome. Do not retry enrollment automatically.');
                }
            }

            $started = $this->invokeOperation([
                'protocol_version' => 1,
                'operation' => 'start_agent',
            ]);

            if (
                $started['phase'] !== 'completed'
                || $started['enrollment_status'] !== 'registered'
                || $started['retry_safe']
            ) {
                throw new RuntimeException('NADI start_agent operation returned an inconsistent outcome.');
            }

            return $started;
        } finally {
            if (function_exists('sodium_memzero')) {
                if (is_string($enrollmentToken)) {
                    sodium_memzero($enrollmentToken);
                }

                if (is_array($enrollmentPayload) && isset($enrollmentPayload['token'])) {
                    sodium_memzero($enrollmentPayload['token']);
                }
            }

            unset($enrollmentPayload, $enrollmentManifestBase64, $releasePayload);
        }
    }


    private function bootstrapHelper(
        array $signedRelease,
        array $hostBootstrapBundle
    ): void {
        $manifestJson = $signedRelease['manifest_json'] ?? null;
        $signature = $signedRelease['signature'] ?? null;
        $manifest = $signedRelease['manifest'] ?? null;

        if (
            ! is_string($manifestJson)
            || $manifestJson === ''
            || ! is_string($signature)
            || $signature === ''
            || ! is_array($manifest)
            || ($manifest['product'] ?? null) !== 'nadi-agent'
            || ! is_string($manifest['version'] ?? null)
            || ! preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/D', $manifest['version'])
        ) {
            throw new RuntimeException('Verified signed release material is incomplete or invalid for helper bootstrap.');
        }

        $architecture = match (php_uname('m')) {
            'x86_64', 'amd64' => 'amd64',
            'aarch64', 'arm64' => 'arm64',
            default => throw new RuntimeException('Unsupported CPU architecture for NADI helper bootstrap.'),
        };

        $binaryPath = $hostBootstrapBundle['binary_path'] ?? null;
        $keyringPath = $hostBootstrapBundle['keyring_path'] ?? null;
        $sourcePath = $hostBootstrapBundle['source_path'] ?? null;
        $binarySha256 = $hostBootstrapBundle['binary_sha256'] ?? null;
        $keyringSha256 = $hostBootstrapBundle['keyring_sha256'] ?? null;
        $sourceSha256 = $hostBootstrapBundle['source_sha256'] ?? null;

        foreach ([
            'bootstrap binary path' => $binaryPath,
            'APT keyring path' => $keyringPath,
            'APT source path' => $sourcePath,
        ] as $label => $path) {
            if (! is_string($path) || $path === '' || ! is_file($path) || is_link($path)) {
                throw new RuntimeException('Verified host bootstrap ' . $label . ' is missing or unsafe.');
            }
        }

        foreach ([
            'bootstrap binary digest' => $binarySha256,
            'APT keyring digest' => $keyringSha256,
            'APT source digest' => $sourceSha256,
        ] as $label => $digest) {
            if (! is_string($digest) || ! preg_match('/^[a-f0-9]{64}$/D', $digest)) {
                throw new RuntimeException('Verified host bootstrap ' . $label . ' is malformed.');
            }
        }

        $stagingRoot = realpath(dirname((string) $binaryPath));
        if (
            $stagingRoot === false
            || realpath(dirname((string) $keyringPath)) !== $stagingRoot
            || realpath(dirname((string) $sourcePath)) !== $stagingRoot
        ) {
            throw new RuntimeException('Host bootstrap assets must be staged in one private directory.');
        }

        foreach ([
            [$binaryPath, $binarySha256, 'bootstrap binary'],
            [$keyringPath, $keyringSha256, 'APT keyring'],
            [$sourcePath, $sourceSha256, 'APT source'],
        ] as [$path, $digest, $label]) {
            $actual = hash_file('sha256', $path);
            if (! is_string($actual) || ! hash_equals($digest, $actual)) {
                throw new RuntimeException('Host bootstrap ' . $label . ' SHA-256 verification failed.');
            }
        }

        $bootstrapDestinationDirectory = '/usr/libexec/nadi';
        $bootstrapTemporaryPath = $bootstrapDestinationDirectory . '/.nadi-apt-bootstrap.tmp';
        $bootstrapPath = $this->bootstrapPath;

        $bootstrapBinary = file_get_contents($binaryPath);
        $keyring = file_get_contents($keyringPath);
        $source = file_get_contents($sourcePath);

        if (
            ! is_string($bootstrapBinary)
            || $bootstrapBinary === ''
            || strlen($bootstrapBinary) > self::MAXIMUM_BOOTSTRAP_BINARY_BYTES
            || ! is_string($keyring)
            || $keyring === ''
            || strlen($keyring) > self::MAXIMUM_BOOTSTRAP_KEYRING_BYTES
            || ! is_string($source)
            || $source === ''
            || strlen($source) > self::MAXIMUM_BOOTSTRAP_SOURCE_BYTES
        ) {
            throw new RuntimeException('Host bootstrap bundle assets are missing or exceed the allowed size.');
        }

        $request = [
            'protocol_version' => 1,
            'manifest_base64' => base64_encode($manifestJson),
            'signature_base64' => $signature,
            'bootstrap_binary_base64' => base64_encode($bootstrapBinary),
            'keyring_base64' => base64_encode($keyring),
            'source_base64' => base64_encode($source),
        ];

        try {
            $requestBody = json_encode(
                $request,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode the signed helper bootstrap request.', 0, $exception);
        }

        if (strlen($requestBody) > self::MAXIMUM_BOOTSTRAP_REQUEST_BYTES) {
            throw new RuntimeException('Signed helper bootstrap request exceeds the allowed size.');
        }

        $this->installRootOwnedBootstrap(
            $binaryPath,
            $bootstrapDestinationDirectory,
            $bootstrapTemporaryPath,
            $bootstrapPath,
            $binarySha256
        );

        $process = new Process([
            $this->trustedSudoPath(),
            '-n',
            '--',
            $bootstrapPath,
            '--request-stdin',
        ]);
        $stdin = $requestBody . "\n";
        $process->setInput($stdin);
        $process->setTimeout(660);
        $process->setEnv([
            'NADI_ENROLLMENT_TOKEN' => false,
            'NADI_AGENT_TOKEN' => false,
        ]);

        try {
            $process->run();

            if (! $process->isSuccessful()) {
                throw new RuntimeException(
                    'NADI helper package bootstrap returned a non-zero exit status. No Agent provisioning or enrollment was attempted.'
                );
            }

            $response = $this->decodeBootstrapResponse($process->getOutput());

            if (
                $response['success'] !== true
                || $response['package_name'] !== self::BOOTSTRAP_PACKAGE_NAME
                || $response['package_version'] !== $manifest['version']
                || $response['architecture'] !== $architecture
            ) {
                throw new RuntimeException(
                    'NADI helper package bootstrap result does not match the signed Agent release. No Agent provisioning or enrollment was attempted.'
                );
            }
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'NADI helper package bootstrap could not be completed. No Agent provisioning or enrollment was attempted.',
                0,
                $exception
            );
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($requestBody);
                sodium_memzero($stdin);
                sodium_memzero($bootstrapBinary);
                sodium_memzero($keyring);
                sodium_memzero($source);
            }

            unset($process, $requestBody, $request);
        }
    }

    private function installRootOwnedBootstrap(
        string $sourcePath,
        string $destinationDirectory,
        string $temporaryPath,
        string $destinationPath,
        string $expectedSha256
    ): void {
        $parentMetadata = new Process([
            $this->trustedSudoPath(),
            '-n',
            '--',
            '/usr/bin/stat',
            '-c',
            '%F:%u:%g:%a',
            '--',
            dirname($destinationDirectory),
        ]);
        $parentMetadata->setTimeout(30);
        $parentMetadata->run();

        if (
            ! $parentMetadata->isSuccessful()
            || ! preg_match('/^directory:0:0:(?:755|750|700)$/D', trim($parentMetadata->getOutput()))
        ) {
            throw new RuntimeException('The parent of the NADI bootstrap directory must be a trusted root-owned directory.');
        }

        $directoryMetadata = new Process([
            $this->trustedSudoPath(),
            '-n',
            '--',
            '/usr/bin/stat',
            '-c',
            '%F:%u:%g:%a',
            '--',
            $destinationDirectory,
        ]);
        $directoryMetadata->setTimeout(30);
        $directoryMetadata->run();

        if (! $directoryMetadata->isSuccessful()) {
            $createDirectory = new Process([
                $this->trustedSudoPath(),
                '-n',
                '--',
                '/usr/bin/mkdir',
                '-m',
                '0755',
                '--',
                $destinationDirectory,
            ]);
            $createDirectory->setTimeout(30);
            $createDirectory->run();

            if (! $createDirectory->isSuccessful()) {
                throw new RuntimeException('Unable to create the root-owned NADI bootstrap directory.');
            }

            $directoryMetadata = new Process([
                $this->trustedSudoPath(),
                '-n',
                '--',
                '/usr/bin/stat',
                '-c',
                '%F:%u:%g:%a',
                '--',
                $destinationDirectory,
            ]);
            $directoryMetadata->setTimeout(30);
            $directoryMetadata->run();
        }

        if (! $directoryMetadata->isSuccessful()) {
            throw new RuntimeException('Unable to inspect the NADI bootstrap directory metadata.');
        }

        $directoryIdentity = trim($directoryMetadata->getOutput());

        if (! preg_match('/^directory:0:0:(?:755|750|700)$/D', $directoryIdentity)) {
            throw new RuntimeException(
                'Existing /usr/libexec/nadi must be a real root-owned directory with a non-writable-by-group-or-other mode.'
            );
        }

        $sourceDirectory = dirname($sourcePath);
        $resolvedSourceDirectory = realpath($sourceDirectory);

        if (
            $resolvedSourceDirectory === false
            || realpath($sourcePath) !== $sourcePath
            || ! str_starts_with($sourcePath, $resolvedSourceDirectory . DIRECTORY_SEPARATOR)
        ) {
            throw new RuntimeException('Staged NADI bootstrap source path is not a stable regular path.');
        }

        $process = new Process([
            $this->trustedSudoPath(),
            '-n',
            '--',
            '/usr/bin/install',
            '-o',
            'root',
            '-g',
            'root',
            '-m',
            '0755',
            '--',
            $sourcePath,
            $temporaryPath,
        ]);
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Unable to stage the verified NADI bootstrap executable under root ownership.');
        }

        $hashProcess = new Process([
            $this->trustedSudoPath(),
            '-n',
            '--',
            '/usr/bin/sha256sum',
            $temporaryPath,
        ]);
        $hashProcess->setTimeout(30);
        $hashProcess->run();

        if (! $hashProcess->isSuccessful()) {
            throw new RuntimeException('Unable to verify the root-owned NADI bootstrap executable.');
        }

        $rootDigest = strtolower(strtok(trim($hashProcess->getOutput()), " \t"));
        if (! is_string($rootDigest) || ! hash_equals($expectedSha256, $rootDigest)) {
            throw new RuntimeException('Root-owned NADI bootstrap executable digest does not match the signed Central manifest.');
        }

        $renameProcess = new Process([
            $this->trustedSudoPath(),
            '-n',
            '--',
            '/usr/bin/mv',
            '-f',
            '--',
            $temporaryPath,
            $destinationPath,
        ]);
        $renameProcess->setTimeout(30);
        $renameProcess->run();

        if (! $renameProcess->isSuccessful()) {
            throw new RuntimeException('Unable to install the verified root-owned NADI bootstrap executable.');
        }

        $this->assertTrustedExecutable($destinationPath, 'NADI APT bootstrap');

        $installedDigestProcess = new Process([
            $this->trustedSudoPath(),
            '-n',
            '--',
            '/usr/bin/sha256sum',
            $destinationPath,
        ]);
        $installedDigestProcess->setTimeout(30);
        $installedDigestProcess->run();

        if (! $installedDigestProcess->isSuccessful()) {
            throw new RuntimeException('Unable to verify the installed root-owned NADI bootstrap executable.');
        }

        $installedDigest = strtolower(strtok(trim($installedDigestProcess->getOutput()), " \t"));
        if (! is_string($installedDigest) || ! hash_equals($expectedSha256, $installedDigest)) {
            throw new RuntimeException('Installed NADI bootstrap executable digest does not match the signed Central manifest.');
        }
    }

    public function decodeBootstrapResponse(string $responseBody): array
    {
        if (
            $responseBody === ''
            || strlen($responseBody) > self::MAXIMUM_RESPONSE_BYTES
        ) {
            throw new RuntimeException('NADI APT bootstrap response is empty or too large.');
        }

        try {
            $response = json_decode(
                $responseBody,
                true,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('NADI APT bootstrap returned invalid JSON.', 0, $exception);
        }

        if (! is_array($response) || array_is_list($response)) {
            throw new RuntimeException('NADI APT bootstrap response must be a JSON object.');
        }

        $expectedKeys = [
            'protocol_version',
            'success',
            'package_name',
            'package_version',
            'architecture',
        ];

        $actualKeys = array_keys($response);
        sort($expectedKeys);
        sort($actualKeys);

        if ($actualKeys !== $expectedKeys) {
            throw new RuntimeException('NADI APT bootstrap response fields are invalid.');
        }

        if (
            $response['protocol_version'] !== 1
            || ! is_bool($response['success'])
            || ! is_string($response['package_name'])
            || ! is_string($response['package_version'])
            || ! is_string($response['architecture'])
            || ! in_array($response['architecture'], ['amd64', 'arm64'], true)
        ) {
            throw new RuntimeException('NADI APT bootstrap response values are invalid.');
        }

        return $response;
    }

    private function assertCentralSourceIps(array $addresses): void
    {
        if (! array_is_list($addresses) || count($addresses) < 1 || count($addresses) > 16) {
            throw new RuntimeException('Infrastructure-verified Central source IP addresses are required for the Agent application endpoint allowlist.');
        }

        $seen = [];

        foreach ($addresses as $address) {
            if (
                ! is_string($address)
                || filter_var($address, FILTER_VALIDATE_IP) === false
                || isset($seen[$address])
            ) {
                throw new RuntimeException('The Central source-IP policy must contain unique, exact IPv4 or IPv6 addresses.');
            }

            $seen[$address] = true;
        }
    }

    private function invokeOperation(array $request): array
    {
        try {
            $requestBody = json_encode(
                $request,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode the provisioning request.', 0, $exception);
        }

        if (strlen($requestBody) > self::MAXIMUM_REQUEST_BYTES) {
            throw new RuntimeException('Provisioning request exceeds the allowed size.');
        }

        $process = new Process($this->invocationCommand());

        $stdin = $requestBody . "\n";
        $process->setInput($stdin);
        $process->setTimeout(360);
        $process->setEnv([
            'NADI_ENROLLMENT_TOKEN' => false,
            'NADI_AGENT_TOKEN' => false,
        ]);

        try {
            try {
                $process->run();
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'NADI privileged provisioning operation could not be completed. If enrollment may have started, do not retry with a new token.',
                    0,
                    $exception
                );
            }

            try {
                $response = $this->decodeResponse($process->getOutput());
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'NADI provisioning helper exited without a valid outcome envelope. Enrollment status may be unknown; do not retry enrollment automatically.',
                    0,
                    $exception
                );
            }

            if (! $process->isSuccessful() || $response['success'] !== true) {
                throw new RuntimeException(sprintf(
                    'NADI provisioning operation "%s" stopped during phase "%s"; enrollment_status="%s"; retry_safe=%s. %s',
                    $request['operation'],
                    $response['phase'],
                    $response['enrollment_status'],
                    $response['retry_safe'] ? 'true' : 'false',
                    $response['message']
                ));
            }

            return $response;
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($requestBody);
                sodium_memzero($stdin);

                if (isset($request['enrollment']['token'])) {
                    sodium_memzero($request['enrollment']['token']);
                }
            }

            unset($process, $requestBody, $request);
        }
    }

    public function decodeResponse(string $responseBody): array
    {
        if (
            $responseBody === ''
            || strlen($responseBody) > self::MAXIMUM_RESPONSE_BYTES
        ) {
            throw new RuntimeException('NADI provisioning helper response is empty or too large.');
        }

        try {
            $response = json_decode(
                $responseBody,
                true,
                16,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            throw new RuntimeException('NADI provisioning helper returned invalid JSON.', 0, $exception);
        }

        if (! is_array($response) || array_is_list($response)) {
            throw new RuntimeException('NADI provisioning helper response must be a JSON object.');
        }

        $expectedKeys = [
            'protocol_version',
            'success',
            'phase',
            'enrollment_status',
            'retry_safe',
            'agent_version',
            'application_count',
            'message',
        ];

        $actualKeys = array_keys($response);
        sort($expectedKeys);
        sort($actualKeys);

        if ($actualKeys !== $expectedKeys) {
            throw new RuntimeException('NADI provisioning helper response fields are invalid.');
        }

        if (
            $response['protocol_version'] !== 1
            || ! is_bool($response['success'])
            || ! is_string($response['phase'])
            || ! in_array($response['phase'], [
                'request_validation',
                'release_verification',
                'existing_installation',
                'os_provisioning',
                'installed',
                'enrollment',
                'broker_configuration',
                'enrolled',
                'service_activation',
                'recovery_required',
                'rolled_back',
                'completed',
            ], true)
            || ! is_string($response['enrollment_status'])
            || ! in_array($response['enrollment_status'], [
                'not_started',
                'unknown',
                'registered',
            ], true)
            || ! is_bool($response['retry_safe'])
            || ! is_string($response['agent_version'])
            || ! is_int($response['application_count'])
            || $response['application_count'] < 0
            || $response['application_count'] > 20
            || ! is_string($response['message'])
            || $response['message'] === ''
            || strlen($response['message']) > 512
        ) {
            throw new RuntimeException('NADI provisioning helper response values are invalid.');
        }

        if (
            ($response['retry_safe'] && $response['enrollment_status'] !== 'not_started')
            || ($response['success'] && (
                ! in_array($response['phase'], ['installed', 'enrolled', 'completed'], true)
                || $response['agent_version'] === ''
                || $response['application_count'] < 1
                || ($response['phase'] === 'installed' && (
                    $response['enrollment_status'] !== 'not_started'
                    || ! $response['retry_safe']
                ))
                || (in_array($response['phase'], ['enrolled', 'completed'], true) && (
                    $response['enrollment_status'] !== 'registered'
                    || $response['retry_safe']
                ))
            ))
            || (! $response['success'] && in_array($response['phase'], ['installed', 'enrolled', 'completed'], true))
        ) {
            throw new RuntimeException('NADI provisioning helper outcome consistency check failed.');
        }

        return $response;
    }

    private function trustedSudoPath(): string
        {
            $path = $this->sudoPath;
    
            for ($attempt = 0; $attempt < 8; $attempt++) {
                clearstatcache(true, $path);
    
                $metadata = lstat($path);
    
                if (! is_array($metadata) || $metadata['uid'] !== 0) {
                    throw new RuntimeException('sudo must resolve through a root-owned executable path.');
                }
    
                if (($metadata['mode'] & 0170000) !== 0120000) {
                    $this->assertTrustedExecutable($path, 'sudo');
    
                    return $path;
                }
    
                $parentDirectory = dirname($path);
                $resolvedParent = realpath($parentDirectory);
    
                if ($resolvedParent === false || $resolvedParent !== $parentDirectory) {
                    throw new RuntimeException('sudo symlink parent directory must be a canonical trusted path.');
                }
    
                $this->assertTrustedDirectoryPath($parentDirectory, 'sudo');
    
                $target = readlink($path);
    
                if (! is_string($target) || $target === '') {
                    throw new RuntimeException('Unable to resolve the trusted sudo symlink.');
                }
    
                $path = str_starts_with($target, DIRECTORY_SEPARATOR)
                    ? $target
                    : $parentDirectory . DIRECTORY_SEPARATOR . $target;
    
                $resolvedTargetParent = realpath(dirname($path));
    
                if (
                    $resolvedTargetParent === false
                    || $resolvedTargetParent !== dirname($path)
                ) {
                    throw new RuntimeException('sudo symlink target must use a canonical trusted directory.');
                }
            }
    
            throw new RuntimeException('sudo symlink chain exceeds the trusted resolution limit.');
        }

    private function assertTrustedDirectoryPath(string $path, string $label): void
        {
            $segments = array_values(array_filter(
                explode(DIRECTORY_SEPARATOR, $path),
                static fn (string $segment): bool => $segment !== ''
            ));
            $currentPath = DIRECTORY_SEPARATOR;
    
            foreach ($segments as $segment) {
                $currentPath = rtrim($currentPath, DIRECTORY_SEPARATOR)
                    . DIRECTORY_SEPARATOR
                    . $segment;
                clearstatcache(true, $currentPath);
    
                $metadata = lstat($currentPath);
    
                if (
                    ! is_array($metadata)
                    || (($metadata['mode'] & 0170000) !== 0040000)
                    || is_link($currentPath)
                    || $metadata['uid'] !== 0
                    || (($metadata['mode'] & 0022) !== 0)
                ) {
                    throw new RuntimeException(
                        $label . ' symlink directory chain must contain only root-owned, non-writable directories.'
                    );
                }
            }
        }

    private function assertTrustedExecutable(string $path, string $label): void
    {
        $currentPath = $path;
        $maximumSymlinkDepth = 8;
        $visitedPaths = [];

        for ($depth = 0; $depth <= $maximumSymlinkDepth; $depth++) {
            clearstatcache(true, $currentPath);

            if (isset($visitedPaths[$currentPath])) {
                throw new RuntimeException(
                    $label . ' executable symlink chain contains a cycle.'
                );
            }

            $visitedPaths[$currentPath] = true;

            $segments = array_values(array_filter(
                explode(DIRECTORY_SEPARATOR, dirname($currentPath)),
                static fn (string $segment): bool => $segment !== ''
            ));
            $directoryPath = DIRECTORY_SEPARATOR;

            foreach ($segments as $segment) {
                $directoryPath = rtrim($directoryPath, DIRECTORY_SEPARATOR)
                    . DIRECTORY_SEPARATOR
                    . $segment;
                clearstatcache(true, $directoryPath);

                $directoryMetadata = lstat($directoryPath);

                if (
                    ! is_array($directoryMetadata)
                    || (($directoryMetadata['mode'] & 0170000) !== 0040000)
                    || is_link($directoryPath)
                    || $directoryMetadata['uid'] !== 0
                    || (($directoryMetadata['mode'] & 0022) !== 0)
                ) {
                    throw new RuntimeException(
                        $label . ' parent directory does not meet the root-owned directory policy.'
                    );
                }
            }

            $metadata = lstat($currentPath);

            if (! is_array($metadata)) {
                throw new RuntimeException(
                    $label . ' is missing or does not meet the root-owned executable policy.'
                );
            }

            $fileType = $metadata['mode'] & 0170000;

            if ($fileType === 0120000) {
                $linkTarget = readlink($currentPath);

                if (
                    $metadata['uid'] !== 0
                    || ! is_string($linkTarget)
                    || $linkTarget === ''
                    || $linkTarget[0] !== DIRECTORY_SEPARATOR
                    || $depth === $maximumSymlinkDepth
                ) {
                    throw new RuntimeException(
                        $label . ' executable symlink does not meet the root-owned symlink policy.'
                    );
                }

                $currentPath = $linkTarget;

                continue;
            }

            if (
                $fileType !== 0100000
                || $metadata['uid'] !== 0
                || (($metadata['mode'] & 0022) !== 0)
                || (($metadata['mode'] & 0100) !== 0100)
            ) {
                throw new RuntimeException(
                    $label . ' is missing or does not meet the root-owned executable policy.'
                );
            }

            return;
        }

        throw new RuntimeException(
            $label . ' executable symlink chain exceeds the allowed depth.'
        );
    }
}
