<?php

namespace Nadi\LaravelAgent\Tests\Unit;

use Nadi\LaravelAgent\Monitoring\ActivationStateReader;
use Orchestra\Testbench\TestCase;

class ActivationStateReaderTest extends TestCase
{
    private string $statePath;

    protected function setUp(): void
    {
        parent::setUp();

        $directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'nadi-control-state-'
            . bin2hex(random_bytes(8));

        mkdir($directory, 0700, true);
        $this->statePath = $directory . DIRECTORY_SEPARATOR . 'control-state.json';

        config([
            'nadi-agent.activation_state_file' => $this->statePath,
            'nadi-agent.activation_application_id' => '123e4567-e89b-42d3-a456-426614174000',
            'nadi-agent.activation_application_key' => 'example-production-abc123',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->statePath)) {
            @unlink($this->statePath);
            @rmdir(dirname($this->statePath));
        }

        parent::tearDown();
    }

    public function test_it_accepts_a_fresh_control_state_for_an_approved_capability(): void
    {
        $this->writeState($this->activeState());

        self::assertTrue(
            (new ActivationStateReader())->allows('health')
        );
        self::assertTrue(
            (new ActivationStateReader())->allows('database')
        );
    }

    public function test_it_denies_when_central_has_not_approved_the_application(): void
    {
        $state = $this->activeState();
        $state['monitoring_enabled'] = false;
        $state['capabilities'] = [];

        $this->writeState($state);

        self::assertFalse(
            (new ActivationStateReader())->allows('health')
        );
    }

    public function test_it_denies_a_stale_control_state(): void
    {
        $state = $this->activeState();
        $state['observed_at'] = now()->subMinutes(10)->toIso8601String();
        $state['valid_until'] = now()->subMinutes(8)->toIso8601String();

        $this->writeState($state);

        self::assertFalse(
            (new ActivationStateReader())->allows('health')
        );
    }

    public function test_it_denies_a_control_state_for_another_application(): void
    {
        $state = $this->activeState();
        $state['application_id'] = '123e4567-e89b-42d3-a456-426614174001';

        $this->writeState($state);

        self::assertFalse(
            (new ActivationStateReader())->allows('health')
        );
    }

    public function test_it_denies_capabilities_not_approved_by_central(): void
    {
        $state = $this->activeState();
        $state['capabilities'] = ['application_metrics'];

        $this->writeState($state);

        self::assertTrue(
            (new ActivationStateReader())->allows('health')
        );
        self::assertFalse(
            (new ActivationStateReader())->allows('database')
        );
    }

    public function test_it_denies_when_the_control_state_is_missing(): void
    {
        self::assertFalse(
            (new ActivationStateReader())->allows('health')
        );
    }

    private function writeState(array $state): void
    {
        file_put_contents(
            $this->statePath,
            json_encode($state, JSON_THROW_ON_ERROR)
        );
        chmod($this->statePath, 0600);
    }

    private function activeState(): array
    {
        return [
            'application_id' => '123e4567-e89b-42d3-a456-426614174000',
            'application_key' => 'example-production-abc123',
            'monitoring_enabled' => true,
            'capabilities' => [
                'application_metrics',
                'database_monitoring',
                'queue_monitoring',
                'scheduler_monitoring',
            ],
            'observed_at' => now()->toIso8601String(),
            'valid_until' => now()->addSeconds(120)->toIso8601String(),
        ];
    }
}
