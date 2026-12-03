<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Support\Facades\Http;
use Nadi\LaravelAgent\Installer\HostBootstrapBundleDownloader;
use Nadi\LaravelAgent\Installer\ReleaseArtifactDownloader;
use Nadi\LaravelAgent\Security\ReleaseManifestVerifier;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class HostBootstrapBundleDownloaderTest extends TestCase
{
    public function test_it_downloads_the_signed_binary_keyring_and_source_assets(): void
    {
        $directory = sys_get_temp_dir() . '/nadi-bootstrap-test-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);

        $binary = "bootstrap-binary\0";
        $keyring = str_repeat("\x99", 128);
        $source = "deb [signed-by=/usr/share/keyrings/nadi-archive-keyring.gpg] https://simfinance.github.io/nadi-agent/apt rc main\n";

        $assets = [
            'bootstrap-amd64' => $binary,
            'nadi-archive-keyring.gpg' => $keyring,
            'nadi.list' => $source,
        ];

        Http::fake([
            'https://github.com/*' => static function ($request) use ($assets) {
                $name = basename(parse_url($request->url(), PHP_URL_PATH));

                return Http::response($assets[$name] ?? '', isset($assets[$name]) ? 200 : 404);
            },
        ]);

        $manifest = [
            'host_bootstrap' => [
                'artifacts' => [
                    [
                        'os' => 'linux',
                        'architecture' => 'amd64',
                        'filename' => 'bootstrap-amd64',
                        'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v1/bootstrap-amd64',
                        'sha256' => hash('sha256', $binary),
                    ],
                    [
                        'os' => 'linux',
                        'architecture' => 'arm64',
                        'filename' => 'bootstrap-arm64',
                        'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v1/bootstrap-arm64',
                        'sha256' => str_repeat('a', 64),
                    ],
                ],
                'keyring' => [
                    'filename' => 'nadi-archive-keyring.gpg',
                    'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v1/nadi-archive-keyring.gpg',
                    'sha256' => hash('sha256', $keyring),
                ],
                'source' => [
                    'filename' => 'nadi.list',
                    'url' => 'https://github.com/simfinance/nadi-agent/releases/download/v1/nadi.list',
                    'sha256' => hash('sha256', $source),
                ],
            ],
        ];

        try {
            $downloader = new HostBootstrapBundleDownloader(
                new ReleaseArtifactDownloader(new ReleaseManifestVerifier())
            );

            $result = $downloader->download($manifest, 'x86_64', $directory);

            self::assertSame('amd64', $result['architecture']);
            self::assertSame(hash('sha256', $binary), $result['binary_sha256']);
            self::assertSame($binary, file_get_contents($result['binary_path']));
            self::assertSame($keyring, file_get_contents($result['keyring_path']));
            self::assertSame($source, file_get_contents($result['source_path']));
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            rmdir($directory);
        }
    }

    public function test_it_rejects_a_manifest_without_a_host_bootstrap_bundle(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Central release manifest does not contain a complete signed host bootstrap bundle.');

        $downloader = new HostBootstrapBundleDownloader(
            new ReleaseArtifactDownloader(new ReleaseManifestVerifier())
        );

        $downloader->download([], 'x86_64', sys_get_temp_dir());
    }

    public function test_it_rejects_an_unsupported_architecture(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported host bootstrap architecture.');

        $downloader = new HostBootstrapBundleDownloader(
            new ReleaseArtifactDownloader(new ReleaseManifestVerifier())
        );

        $downloader->download([
            'host_bootstrap' => [
                'artifacts' => [],
                'keyring' => [],
                'source' => [],
            ],
        ], 'i686', sys_get_temp_dir());
    }
}
