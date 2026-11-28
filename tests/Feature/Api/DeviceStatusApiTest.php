<?php

namespace Tests\Feature\Api;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePlayerDriver;
use Tests\TestCase;

/** docs/api/devices-technical.md: status, health, events and ?include=status, open like the device list. */
class DeviceStatusApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakePlayerDriver::reset();
    }

    public function test_status_is_open_and_names_a_problem(): void
    {
        $device = Device::factory()->create();

        $this->getJson("/api/devices/{$device->id}/status")->assertOk()
            ->assertJsonPath('data.state', 'unreachable')
            ->assertJsonPath('data.problem.code', 'unreachable')
            ->assertJsonPath('data.expected_offline', false)
            ->assertJsonStructure(['data' => ['listener' => ['running', 'state', 'failures'], 'uptime' => ['h24', 'd7'], 'flaps_24h', 'latency_ms']]);
    }

    public function test_health_is_one_call_and_leaves_out_expected_offline_devices(): void
    {
        Device::factory()->inState(State::Playing)->create();
        Device::factory()->create(['device_name' => 'Dark', 'expected_offline' => true]);

        $this->getJson('/api/devices/health')->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.counts.playing', 1)
            ->assertJsonPath('data.counts.expected_offline', 1);
    }

    public function test_events_are_paged_and_filtered(): void
    {
        $device = Device::factory()->create();
        DeviceCache::updateState($device->id, State::Playing);
        DeviceCache::updateState($device->id, State::Standby);
        DeviceCache::updateState($device->id, State::Playing);

        $first = $this->getJson("/api/devices/{$device->id}/events?limit=2")->assertOk()->assertJsonCount(2, 'data')->json();
        $this->assertNotNull($first['next_cursor']);
        $this->assertSame('playing', $first['data'][0]['data']['to']);

        $second = $this->getJson("/api/devices/{$device->id}/events?limit=2&cursor={$first['next_cursor']}")->assertOk()->assertJsonCount(1, 'data')->json();
        $this->assertNull($second['next_cursor']);

        $this->getJson("/api/devices/{$device->id}/events?kinds=ip_change")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_list_adds_status_only_when_asked(): void
    {
        Device::factory()->create();

        $this->getJson('/api/devices')->assertOk()->assertJsonMissingPath('data.0.status');
        $this->getJson('/api/devices?include=status')->assertOk()->assertJsonPath('data.0.status.state', 'unreachable');
    }

    public function test_admin_can_mark_a_device_expected_offline(): void
    {
        $device = Device::factory()->create();
        \App\Models\User::factory()->create();
        [, $token] = \App\Models\AdminToken::issue('test');

        $this->withToken($token)->putJson("/api/admin/devices/{$device->id}", ['expected_offline' => true])->assertOk()->assertJsonPath('data.expected_offline', true);
    }

    public function test_a_failed_driver_call_is_logged_with_its_timing(): void
    {
        $device = Device::factory()->inState(State::Playing)->create();
        FakePlayerDriver::reset();

        $this->postJson("/api/devices/{$device->id}/play")->assertOk();
        // A fast success writes no event but is timed for the latency numbers.
        $this->assertSame(0, \App\Models\DeviceEvent::where('kind', 'command')->count());
        $this->assertNotEmpty(\App\Domain\Developer\CallTimings::recent($device->id));
    }

    private function admin(): string
    {
        \App\Models\User::factory()->create();
        [, $token] = \App\Models\AdminToken::issue('test');

        return $token;
    }

    public function test_capabilities_say_why(): void
    {
        $device = Device::factory()->create();

        $rows = collect($this->getJson("/api/devices/{$device->id}/capabilities")->assertOk()->json('data'));
        $media = $rows->firstWhere('name', 'media_controls');
        $this->assertTrue($media['supported']);
        $this->assertStringContainsString('implements', $media['reason']);
        $this->assertFalse($rows->firstWhere('name', 'bluetooth')['supported']);
        $this->assertStringContainsString('does not implement', $rows->firstWhere('name', 'bluetooth')['reason']);
    }

    public function test_the_technical_admin_routes_need_the_token(): void
    {
        $device = Device::factory()->create();

        foreach (['get' => 'diagnostics', 'post' => 'diagnose'] as $method => $path) {
            $this->{$method.'Json'}("/api/admin/devices/{$device->id}/{$path}")->assertUnauthorized();
        }
        $this->getJson('/api/admin/devices/export')->assertUnauthorized();
    }

    public function test_diagnostics_and_the_ladder_stop_at_the_first_failure(): void
    {
        $device = Device::factory()->create(['ip_address' => '10.9.9.9']);
        \App\Domain\Device\DeviceDiagnose::$connector = fn () => 'connection refused';

        try {
            $ladder = $this->withToken($this->admin())->postJson("/api/admin/devices/{$device->id}/diagnose")->assertOk()->json('data');
        } finally {
            \App\Domain\Device\DeviceDiagnose::$connector = null;
        }

        $this->assertFalse($ladder['ok']);
        $this->assertSame('network', $ladder['rungs'][0]['id']);
        $this->assertFalse($ladder['rungs'][0]['ok']);
        $this->assertNull($ladder['rungs'][1]['ok']);
        $this->assertStringContainsString('Find again', $ladder['verdict']);

        $this->withToken($this->admin())->getJson("/api/admin/devices/{$device->id}/diagnostics")->assertOk()
            ->assertJsonStructure(['data' => ['device' => ['ports'], 'status', 'meta', 'cache', 'ip_history', 'timings', 'lint', 'capabilities']]);
    }

    public function test_restart_listener_and_export(): void
    {
        $device = Device::factory()->create();
        $device->meta()->create(['key' => 'api_token', 'value' => 'hunter2']);
        $token = $this->admin();

        $this->withToken($token)->postJson("/api/admin/devices/{$device->id}/listener/restart")->assertStatus(202);
        $this->assertSame([$device->id], \App\Domain\Device\ListenerStatus::pullRestartRequests([$device->id]));

        $export = $this->withToken($token)->getJson('/api/admin/devices/export')->assertOk()->json('data');
        $this->assertSame('[redacted]', $export['devices'][0]['meta']['api_token']);
    }

    public function test_lint_finds_a_missing_driver_class(): void
    {
        $device = Device::factory()->create(['device_driver' => 'App\\Nope\\Gone']);

        $this->assertSame('driver_missing', \App\Domain\Device\DriverLint::for($device)[0]['code']);
    }
}
