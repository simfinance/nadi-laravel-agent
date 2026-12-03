<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Security\ReleaseManifestVerifier;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class ReleaseManifestVerifierTest extends TestCase
{
    private const KEY_ID = 'nadi-agent-release-2026-01';

    private const ED25519_SPKI_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    public function test_it_verifies_a_signed_release_manifest_with_a_pem_public_key(): void
    {
        [$manifestJson, $signature, $publicKeyPem, $fingerprint] = $this->signedManifest();

        $manifest = (new ReleaseManifestVerifier())->verify(
            $manifestJson,
            $signature,
            $publicKeyPem,
            self::KEY_ID,
            $fingerprint
        );

        self::assertSame('nadi-agent', $manifest['product']);
        self::assertSame(self::KEY_ID, $manifest['key_id']);
        self::assertSame('0.7.5-dev', $manifest['version']);
        self::assertSame(1, $manifest['protocol_version']);
    }

    public function test_it_rejects_a_manifest_that_was_modified_after_signing(): void
    {
        [$manifestJson, $signature, $publicKeyPem, $fingerprint] = $this->signedManifest();

        $manifestJson = str_replace('0.7.5', '0.7.6', $manifestJson);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Release manifest signature verification failed.');

        (new ReleaseManifestVerifier())->verify(
            $manifestJson,
            $signature,
            $publicKeyPem,
            self::KEY_ID,
            $fingerprint
        );
    }

    public function test_it_rejects_a_manifest_signed_with_an_unexpected_key_id(): void
    {
        [$manifestJson, $signature, $publicKeyPem, $fingerprint] = $this->signedManifest();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Release manifest key ID does not match the trusted key.');

        (new ReleaseManifestVerifier())->verify(
            $manifestJson,
            $signature,
            $publicKeyPem,
            'nadi-agent-release-unexpected',
            $fingerprint
        );
    }

    public function test_it_rejects_a_public_key_with_an_unexpected_fingerprint(): void
    {
        [$manifestJson, $signature, $publicKeyPem] = $this->signedManifest();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Release public key fingerprint verification failed.');

        (new ReleaseManifestVerifier())->verify(
            $manifestJson,
            $signature,
            $publicKeyPem,
            self::KEY_ID,
            str_repeat('0', 64)
        );
    }


    public function test_it_accepts_central_signed_host_bootstrap_assets(): void
    {
        [$manifestJson, $signature, $publicKeyPem, $fingerprint] = $this->signedManifest(true);

        $manifest = (new ReleaseManifestVerifier())->verify(
            $manifestJson,
            $signature,
            $publicKeyPem,
            self::KEY_ID,
            $fingerprint
        );

        self::assertArrayHasKey('host_bootstrap', $manifest);
        self::assertCount(2, $manifest['host_bootstrap']['artifacts']);
        self::assertSame('nadi-archive-keyring.gpg', $manifest['host_bootstrap']['keyring']['filename']);
    }

    public function test_it_rejects_host_bootstrap_assets_with_a_non_github_url(): void
    {
        [$manifestJson, $signature, $publicKeyPem, $fingerprint] = $this->signedManifest(true);
        $manifest = json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR);
        $manifest['host_bootstrap']['source']['url'] = 'https://evil.example/nadi.list';
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $der = self::ED25519_SPKI_PREFIX . $publicKey;
        $publicKeyPem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $signature = base64_encode(sodium_crypto_sign_detached($manifestJson, $secretKey));
        $fingerprint = hash('sha256', $der);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Host bootstrap asset URL must be a credential-free HTTPS GitHub URL.');

        (new ReleaseManifestVerifier())->verify(
            $manifestJson,
            $signature,
            $publicKeyPem,
            self::KEY_ID,
            $fingerprint
        );
    }

    private function signedManifest(bool $includeHostBootstrap = false): array
    {
        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $der = self::ED25519_SPKI_PREFIX . $publicKey;
        $publicKeyPem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        $manifest = [
            'schema_version' => 1,
            'product' => 'nadi-agent',
            'key_id' => self::KEY_ID,
            'version' => '0.7.5-dev',
            'protocol_version' => 1,
            'released_at' => '2026-11-22T00:00:00Z',
            'artifacts' => [
                [
                    'os' => 'linux',
                    'architecture' => 'amd64',
                    'filename' => 'nadi-agent',
                    'url' => 'https://releases.example.org/nadi-agent',
                    'sha256' => str_repeat('a', 64),
                ],
            ],
        ];

        if ($includeHostBootstrap) {
            $manifest['host_bootstrap'] = [
                'artifacts' => [
                    [
                        'os' => 'linux',
                        'architecture' => 'amd64',
                        'filename' => 'nadi-apt-bootstrap-linux-amd64',
                        'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v0.7.5-dev/nadi-apt-bootstrap-linux-amd64',
                        'sha256' => str_repeat('b', 64),
                    ],
                    [
                        'os' => 'linux',
                        'architecture' => 'arm64',
                        'filename' => 'nadi-apt-bootstrap-linux-arm64',
                        'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v0.7.5-dev/nadi-apt-bootstrap-linux-arm64',
                        'sha256' => str_repeat('c', 64),
                    ],
                ],
                'keyring' => [
                    'filename' => 'nadi-archive-keyring.gpg',
                    'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v0.7.5-dev/nadi-archive-keyring.gpg',
                    'sha256' => str_repeat('d', 64),
                ],
                'source' => [
                    'filename' => 'nadi.list',
                    'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v0.7.5-dev/nadi.list',
                    'sha256' => str_repeat('e', 64),
                ],
            ];
        }

        $manifestJson = json_encode(
            $manifest,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        $signature = sodium_crypto_sign_detached($manifestJson, $secretKey);

        return [
            $manifestJson,
            base64_encode($signature),
            $publicKeyPem,
            hash('sha256', $der),
        ];
    }
}
