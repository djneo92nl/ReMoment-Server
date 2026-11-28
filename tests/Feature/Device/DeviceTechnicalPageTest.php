<?php

namespace Tests\Feature\Device;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Livewire\DeviceTechnical;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakePlayerDriver;
use Tests\TestCase;

class DeviceTechnicalPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakePlayerDriver::reset();
    }

    public function test_the_page_is_open_and_shows_health_timeline_and_the_api(): void
    {
        $device = Device::factory()->create();
        DeviceCache::updateState($device->id, State::Playing);

        $this->get("/devices/{$device->id}/technical")->assertOk()->assertSee('Health')->assertSee('Timeline');

        Livewire::test(DeviceTechnical::class, ['device' => $device])
            ->assertSee('unknown → playing')->assertSee('Use this device')
            ->assertSee("api/devices/{$device->id}/status")
            ->assertSee('does not implement')
            ->assertDontSee('Restart listener');
    }

    public function test_the_buttons_need_the_admin_login(): void
    {
        $device = Device::factory()->create();

        Livewire::test(DeviceTechnical::class, ['device' => $device])->call('restartListener')->assertForbidden();

        $this->actingAs(User::factory()->create());
        Livewire::test(DeviceTechnical::class, ['device' => $device])->assertSee('Restart listener')
            ->call('restartListener')->assertSee('Restart requested')
            ->call('toggleExpectedOffline')->assertSee('expected offline');
        $this->assertTrue($device->fresh()->expected_offline);
    }

    public function test_the_ladder_runs_for_an_admin(): void
    {
        $device = Device::factory()->create(['ip_address' => '10.1.1.1']);
        \App\Domain\Device\DeviceDiagnose::$connector = fn () => 'timed out';
        $this->actingAs(User::factory()->create());

        try {
            Livewire::test(DeviceTechnical::class, ['device' => $device])->call('diagnose')->assertSee('does not answer on the network');
        } finally {
            \App\Domain\Device\DeviceDiagnose::$connector = null;
        }
    }

    public function test_the_use_this_device_rows_only_name_routes_that_exist(): void
    {
        $device = Device::factory()->create();
        $rows = \App\Domain\Device\DeviceDiagnostics::useThisDevice($device, ['media_controls', 'volume_control']);

        $this->assertGreaterThan(5, count($rows));
        $this->assertSame(
            count(array_filter(\App\Domain\Device\DeviceDiagnostics::ENDPOINTS, fn ($e) => in_array($e[0], [null, 'media_controls', 'volume_control'], true))) + 2,
            count($rows),
            'a route behind "Use this device" was renamed or removed',
        );
    }

    public function test_features_can_be_read_and_run_from_the_page_and_the_console_makes_one(): void
    {
        $device = Device::factory()->inState(State::Playing)->create(['ip_address' => '10.0.0.5']);
        $this->actingAs(User::factory()->create());

        Livewire::test(DeviceTechnical::class, ['device' => $device])
            ->assertSee('Features')->assertSee('std.volume')
            ->set('inputs', ['std.volume' => ['value' => 12]])->call('runFeature', 'std.volume')->assertSee('12')
            ->call('readFeature', 'std.volume')->assertSee('feature-result', false);

        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['temp' => 41, 'name' => 'x'])]);
        Livewire::test(DeviceTechnical::class, ['device' => $device])
            ->set('consolePath', '/status')->call('consoleGet')->assertSee('/temp')
            ->call('pickPointer', '/temp')->set('newLabel', 'Temperature')->call('makeFeature')->assertSee('Temperature');

        $this->assertSame(1, \App\Models\DeviceFeature::count());
    }
}
