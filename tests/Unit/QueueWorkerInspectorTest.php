<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Http\Controllers\BridgeController;
use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Nadi\LaravelAgent\Monitoring\MetricsRecorder;
use Nadi\LaravelAgent\Monitoring\QueueWorkerHeartbeat;
use Nadi\LaravelAgent\Monitoring\QueueWorkerInspector;
use Orchestra\Testbench\TestCase;

class QueueWorkerInspectorTest extends TestCase
{
    public function test_it_reports_sync_queue_as_unsupported_without_inventing_workers(): void
    {
        config([
            'queue.default' => 'sync',
        ]);

        $result = (new QueueWorkerInspector())->collect();

        self::assertSame('unsupported', $result['status']);
        self::assertSame('sync', $result['driver']);
        self::assertSame('available', $result['process_inspection']['status']);
        self::assertSame('linux_procfs', $result['process_inspection']['source']);
        self::assertSame('unsupported', $result['workers']['heartbeat']['status']);
        self::assertSame(0, $result['workers']['heartbeat']['fresh']);
        self::assertSame(0, $result['workers']['heartbeat']['stale']);
        self::assertSame(0, $result['workers']['heartbeat']['missing']);
    }

    public function test_it_does_not_write_worker_heartbeat_without_an_active_queue_grant(): void
    {
        $activationStateReader = $this->createMock(ActivationStateReader::class);
        $activationStateReader
            ->expects(self::once())
            ->method('allows')
            ->with('queue')
            ->willReturn(false);

        $heartbeat = new QueueWorkerHeartbeat($activationStateReader);

        $heartbeat->record();
    }

    public function test_it_returns_a_bounded_queue_response_envelope_even_for_unsupported_drivers(): void
    {
        config([
            'queue.default' => 'sync',
        ]);

        $response = (new BridgeController())->queue(
            new QueueWorkerInspector(),
            new MetricsRecorder()
        );
        $payload = json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(true, $payload['success']);
        self::assertSame('unsupported', $payload['data']['status']);
        self::assertSame('available', $payload['data']['job_metrics']['status']);
    }

    public function test_it_reports_available_when_a_fixture_worker_has_a_fresh_heartbeat(): void
    {
        config([
            'queue.default' => 'database',
        ]);

        [$process, $processId, $fixturePath] = $this->startFixtureWorker();

        try {
            $this->writeFixtureHeartbeat($processId, now()->toISOString());

            $result = (new QueueWorkerInspector())->collect();

            self::assertSame('available', $result['status']);
            self::assertSame(1, $result['workers']['running']);
            self::assertSame('fresh', $result['workers']['heartbeat']['status']);
            self::assertSame(1, $result['workers']['heartbeat']['fresh']);
            self::assertSame(0, $result['workers']['heartbeat']['stale']);
        } finally {
            $this->stopFixtureWorker($process, $processId, $fixturePath);
        }
    }

    public function test_it_reports_degraded_when_a_fixture_worker_has_a_stale_heartbeat(): void
    {
        config([
            'queue.default' => 'database',
        ]);

        [$process, $processId, $fixturePath] = $this->startFixtureWorker();

        try {
            $this->writeFixtureHeartbeat(
                $processId,
                now()->subSeconds(600)->toISOString()
            );

            $result = (new QueueWorkerInspector())->collect();

            self::assertSame('degraded', $result['status']);
            self::assertSame(1, $result['workers']['running']);
            self::assertSame('stale', $result['workers']['heartbeat']['status']);
            self::assertSame(1, $result['workers']['heartbeat']['stale']);
        } finally {
            $this->stopFixtureWorker($process, $processId, $fixturePath);
        }
    }

    public function test_it_fails_closed_when_procfs_access_is_denied(): void
    {
        $procRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nadi-proc-' . bin2hex(random_bytes(8));

        mkdir($procRoot, 0700, true);
        mkdir($procRoot . DIRECTORY_SEPARATOR . 'self', 0700, true);
        file_put_contents($procRoot . DIRECTORY_SEPARATOR . 'self' . DIRECTORY_SEPARATOR . 'cmdline', '');

        $inspector = new class($procRoot) extends QueueWorkerInspector
        {
            protected function readProcFile(string $path): string|false
            {
                if (str_ends_with($path, DIRECTORY_SEPARATOR . 'self' . DIRECTORY_SEPARATOR . 'cmdline')) {
                    return false;
                }

                return parent::readProcFile($path);
            }
        };

        try {
            $this->expectException(\RuntimeException::class);
            $inspector->collect();
        } finally {
            @unlink($procRoot . DIRECTORY_SEPARATOR . 'self' . DIRECTORY_SEPARATOR . 'cmdline');
            @rmdir($procRoot . DIRECTORY_SEPARATOR . 'self');
            @rmdir($procRoot);
        }
    }

    private function startFixtureWorker(): array
    {
        $fixturePath = tempnam(sys_get_temp_dir(), 'nadi-queue-worker-');

        file_put_contents($fixturePath, "<?php\nsleep(30);\n");

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            [
                PHP_BINARY,
                $fixturePath,
                base_path('artisan'),
                'queue:work',
                '--sleep=1',
            ],
            $descriptors,
            $pipes,
            base_path()
        );

        if (! is_resource($process)) {
            @unlink($fixturePath);
            self::fail('Unable to start fixture queue worker process.');
        }

        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_get_status($process);
        $processId = (int) ($status['pid'] ?? 0);

        if ($processId < 1) {
            proc_terminate($process);
            proc_close($process);
            @unlink($fixturePath);
            self::fail('Unable to determine fixture queue worker PID.');
        }

        usleep(100000);

        return [$process, $processId, $fixturePath];
    }

    private function writeFixtureHeartbeat(int $processId, string $heartbeatAt): void
    {
        $directory = storage_path('framework/cache/nadi/queue-heartbeats');

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents(
            $directory . DIRECTORY_SEPARATOR . $processId . '.json',
            json_encode([
                'pid' => $processId,
                'heartbeat_at' => $heartbeatAt,
            ], JSON_THROW_ON_ERROR)
        );
    }

    private function stopFixtureWorker(mixed $process, int $processId, string $fixturePath): void
    {
        @unlink(
            storage_path('framework/cache/nadi/queue-heartbeats/' . $processId . '.json')
        );

        $status = proc_get_status($process);

        if ($status['running']) {
            proc_terminate($process);
        }

        proc_close($process);
        @unlink($fixturePath);
    }
}
