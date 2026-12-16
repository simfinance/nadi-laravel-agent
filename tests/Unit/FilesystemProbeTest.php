<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Monitoring\FilesystemProbe;
use Orchestra\Testbench\TestCase;

class FilesystemProbeTest extends TestCase
{
    public function test_it_reports_storage_read_write_and_disk_usage(): void
    {
        $result = (new FilesystemProbe())->collect();

        self::assertSame('available', $result['status']);
        self::assertGreaterThan(0, $result['disk_total_bytes']);
        self::assertGreaterThanOrEqual(0, $result['disk_free_bytes']);
        self::assertSame(4096, $result['storage_write']['bytes']);
        self::assertSame(4096, $result['storage_read']['bytes']);
        self::assertGreaterThanOrEqual(0, $result['storage_write']['latency_ms']);
        self::assertGreaterThanOrEqual(0, $result['storage_read']['latency_ms']);
    }
}
