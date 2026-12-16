<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Support\Facades\Http;
use Nadi\LaravelAgent\Installer\ReleaseArtifactDownloader;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class ReleaseArtifactDownloaderTest extends TestCase
{
    public function test_it_downloads_an_artifact_without_checksum_metadata(): void
    {
        $content = "NADI Agent test binary\0";
        $directory = $this->createStagingDirectory();

        Http::fake([
            'https://releases.example.org/*' => Http::response($content, 200),
        ]);

        $downloader = new ReleaseArtifactDownloader();
        $path = $downloader->download([
            'filename' => 'nadi-agent-linux-amd64',
            'url' => 'https://releases.example.org/nadi-agent-linux-amd64',
        ], $directory);

        self::assertSame($content, file_get_contents($path));
        self::assertSame(0600, fileperms($path) & 0777);

        unlink($path);
        rmdir($directory);
    }

    public function test_it_rejects_an_artifact_download_over_http(): void
    {
        $directory = $this->createStagingDirectory();
        $downloader = new ReleaseArtifactDownloader();

        try {
            $downloader->download([
                'filename' => 'nadi-agent-linux-amd64',
                'url' => 'http://releases.example.org/nadi-agent-linux-amd64',
            ], $directory);

            self::fail('Expected HTTP artifact URL to be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('Agent artifact URL must be a valid HTTPS URL.', $exception->getMessage());
        }

        rmdir($directory);
    }

    private function createStagingDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/nadi-release-test-' . bin2hex(random_bytes(8));

        mkdir($directory, 0700, true);

        return $directory;
    }
}
