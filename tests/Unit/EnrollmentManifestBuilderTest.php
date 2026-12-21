<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Contracts\Foundation\Application;
use Nadi\LaravelAgent\Installer\EnrollmentManifestBuilder;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class EnrollmentManifestBuilderTest extends TestCase
{
    private string $applicationPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applicationPath = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'nadi-enrollment-'
            . bin2hex(random_bytes(8));

        mkdir($this->applicationPath, 0700, true);
        file_put_contents($this->applicationPath . '/artisan', "<?php\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->applicationPath) && is_dir($this->applicationPath)) {
            if (is_file($this->applicationPath . '/artisan')) {
                unlink($this->applicationPath . '/artisan');
            }

            rmdir($this->applicationPath);
        }

        parent::tearDown();
    }

    public function test_it_builds_a_manifest_for_only_the_current_laravel_application(): void
    {
        config([
            'app.url' => 'https://example.org',
            'app.name' => 'Example App',
            'app.env' => 'production',
        ]);

        $application = $this->createMock(Application::class);
        $application->method('basePath')->willReturn($this->applicationPath);
        $application->method('version')->willReturn('13.0.0');

        $manifest = (new EnrollmentManifestBuilder($application))->build();

        self::assertCount(1, $manifest['applications']);
        self::assertSame(
            'https://example.org',
            $manifest['applications'][0]['base_url']
        );
        self::assertSame(
            '13.0.0',
            $manifest['applications'][0]['framework_version']
        );
        self::assertStringStartsWith(
            'example-app-production-',
            $manifest['applications'][0]['application_key']
        );
    }

    public function test_it_rejects_a_non_https_application_url(): void
    {
        config([
            'app.url' => 'http://example.org',
            'app.name' => 'Example App',
            'app.env' => 'production',
        ]);

        $application = $this->createMock(Application::class);
        $application->method('basePath')->willReturn($this->applicationPath);

        $this->expectException(RuntimeException::class);

        (new EnrollmentManifestBuilder($application))->build();
    }
}
