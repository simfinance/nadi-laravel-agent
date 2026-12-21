<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Illuminate\Support\Str;
use Nadi\LaravelAgent\Installer\RegistrationStore;
use Orchestra\Testbench\TestCase;

class RegistrationStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'nadi-registration-'
            . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            @unlink($path);
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    public function test_it_persists_a_public_agent_instance_id_before_enrollment(): void
    {
        $store = new RegistrationStore($this->directory);
        $first = $store->agentInstanceId();
        $second = $store->agentInstanceId();

        self::assertTrue(Str::isUuid($first));
        self::assertSame($first, $second);
        self::assertFileExists($this->directory . DIRECTORY_SEPARATOR . 'agent-instance-id');
    }

    public function test_it_stores_and_loads_the_central_application_registration(): void
    {
        $store = new RegistrationStore($this->directory);
        $agentInstanceId = $store->agentInstanceId();

        $registration = [
            'agent_instance_id' => $agentInstanceId,
            'application_id' => (string) Str::uuid(),
            'application_key' => 'example-production-123456',
        ];

        $store->save($registration);

        self::assertSame($registration, $store->load());
    }
}
