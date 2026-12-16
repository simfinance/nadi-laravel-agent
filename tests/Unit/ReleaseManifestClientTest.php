<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Support\Facades\Http;
use Nadi\LaravelAgent\Installer\ReleaseManifestClient;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class ReleaseManifestClientTest extends TestCase
{
    public function test_it_fetches_an_unsigned_central_manifest_over_https(): void
    {
        config([
            'nadi-agent.release_manifest_url' => 'https://nadi.example.org/api/v1/nadi/releases/manifest',
        ]);

        Http::fake([
            'https://nadi.example.org/api/v1/nadi/releases/manifest' => Http::response([
                'schema_version' => 1,
                'product' => 'nadi-agent',
                'version' => '0.7.5-dev',
                'protocol_version' => 1,
                'artifacts' => [
                    [
                        'os' => 'linux',
                        'architecture' => 'amd64',
                        'filename' => 'nadi-agent-linux-amd64',
                        'url' => 'https://releases.example.org/nadi-agent-linux-amd64',
                    ],
                ],
            ]),
        ]);

        $release = app(ReleaseManifestClient::class)->fetchRelease();

        self::assertSame('0.7.5-dev', $release['manifest']['version']);
        self::assertArrayNotHasKey('signature', $release);
        self::assertArrayNotHasKey('sha256', $release['manifest']['artifacts'][0]);
    }

    public function test_it_rejects_a_manifest_response_that_is_not_valid_json(): void
    {
        config([
            'nadi-agent.release_manifest_url' => 'https://nadi.example.org/api/v1/nadi/releases/manifest',
        ]);

        Http::fake([
            'https://nadi.example.org/api/v1/nadi/releases/manifest' => Http::response('{invalid', 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('NADI release manifest contains invalid JSON.');

        app(ReleaseManifestClient::class)->fetchRelease();
    }

    public function test_it_maps_php_architecture_names_to_manifest_architectures(): void
    {
        $client = app(ReleaseManifestClient::class);
        $manifest = [
            'artifacts' => [
                [
                    'os' => 'linux',
                    'architecture' => 'amd64',
                    'filename' => 'nadi-agent-linux-amd64',
                    'url' => 'https://releases.example.org/nadi-agent-linux-amd64',
                ],
                [
                    'os' => 'linux',
                    'architecture' => 'arm64',
                    'filename' => 'nadi-agent-linux-arm64',
                    'url' => 'https://releases.example.org/nadi-agent-linux-arm64',
                ],
            ],
        ];

        self::assertSame(
            'nadi-agent-linux-amd64',
            $client->selectArtifact($manifest, 'x86_64')['filename']
        );
        self::assertSame(
            'nadi-agent-linux-arm64',
            $client->selectArtifact($manifest, 'aarch64')['filename']
        );
    }

    public function test_it_rejects_manifest_download_over_http(): void
    {
        config([
            'nadi-agent.release_manifest_url' => 'http://nadi.example.org/api/v1/nadi/releases/manifest',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('NADI release manifest URL must be a valid HTTPS URL.');

        app(ReleaseManifestClient::class)->fetchRelease();
    }
}
