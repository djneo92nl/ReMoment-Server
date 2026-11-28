<?php

namespace Tests\Feature\Device;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\DeviceEvents;
use App\Domain\Device\DeviceStatus;
use App\Domain\Device\ListenerStatus;
use App\Domain\Device\State;
use App\Models\Device;
use App\Models\DeviceEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeviceEventsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_state_change_is_logged_but_a_heartbeat_is_not(): void
    {
        $device = Device::factory()->create();

        DeviceCache::updateState($device->id, State::Playing);
        DeviceCache::updateState($device->id, State::Playing);
        DeviceCache::updateState($device->id, State::Standby);

        $rows = DeviceEvent::where('device_id', $device->id)->where('kind', 'state')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['from' => null, 'to' => 'playing'], $rows[0]->data);
        $this->assertSame(['from' => 'playing', 'to' => 'standby'], $rows[1]->data);
    }

    public function test_listener_changes_errors_and_address_changes_are_logged(): void
    {
        $device = Device::factory()->create(['ip_address' => '10.0.0.1']);

        ListenerStatus::transition($device->id, ListenerStatus::RETRYING, 'ended (1)', ['failures' => 2]);
        ListenerStatus::error($device->id, 'boom');
        ListenerStatus::error($device->id, 'boom');   // same message within ten minutes: one row
        $device->update(['ip_address' => '10.0.0.2']);

        $this->assertSame(1, DeviceEvent::where('kind', 'listener')->count());
        $this->assertSame(1, DeviceEvent::where('kind', 'listener_error')->count());
        $this->assertSame(['from' => '10.0.0.1', 'to' => '10.0.0.2'], DeviceEvent::where('kind', 'ip_change')->first()->data);
    }

    public function test_only_failed_or_slow_commands_are_logged(): void
    {
        $device = Device::factory()->create();

        DeviceEvents::command($device->id, 'volume', 120);
        DeviceEvents::command($device->id, 'volume', 2500);
        DeviceEvents::command($device->id, 'play', 80, 'timeout');

        $this->assertSame(2, DeviceEvent::where('kind', 'command')->count());
    }

    public function test_the_stale_detector_marks_a_silent_device_unreachable(): void
    {
        $device = Device::factory()->inState(State::Playing)->create();
        \Illuminate\Support\Facades\Cache::forget("device:{$device->id}:state");   // expired without a word

        $this->assertSame([$device->id], DeviceEvents::detectStale());
        $this->assertSame(State::Unreachable, DeviceCache::getState($device->id));
        $this->assertSame(1, DeviceEvent::where('kind', 'stale')->count());
        $this->assertSame('unreachable', DeviceEvent::where('kind', 'state')->orderByDesc('id')->first()->data['to']);
        $this->assertSame([], DeviceEvents::detectStale());   // known to be down now
        $this->assertContains("remoment/player/{$device->id}/status", $this->mqtt->topics());
        $this->assertContains('remoment/server/devices', $this->mqtt->topics());
    }

    public function test_a_device_that_was_never_seen_is_not_marked_stale(): void
    {
        Device::factory()->create();

        $this->assertSame([], DeviceEvents::detectStale());
    }

    public function test_uptime_and_flaps_come_from_the_log(): void
    {
        $device = Device::factory()->create();
        $row = fn (string $to, ?string $from, $at) => DeviceEvent::create(['device_id' => $device->id, 'kind' => 'state', 'data' => compact('from', 'to'), 'created_at' => $at]);

        $row('playing', null, now()->subHours(20));
        $row('unreachable', 'playing', now()->subHours(12));
        $row('standby', 'unreachable', now()->subHours(8));

        $uptime = DeviceStatus::uptime($device->id, now()->subDay());
        // Known from -20 h: up 8 h, down 4 h, up 8 h of the 20 observed hours = 80 %.
        $this->assertEqualsWithDelta(80.0, $uptime, 0.2);
        $this->assertSame(1, DeviceStatus::flaps($device->id, now()->subDay()));
        $this->assertNull(DeviceStatus::uptime(Device::factory()->create()->id, now()->subDay()));
    }

    public function test_status_names_the_problem_and_expected_offline_silences_it(): void
    {
        $device = Device::factory()->create();   // no cached state: unreachable

        $this->assertSame('unreachable', DeviceStatus::for($device)['problem']['code']);

        $device->update(['expected_offline' => true]);
        $this->assertNull(DeviceStatus::for($device->fresh())['problem']);
        $this->assertSame(1, DeviceStatus::fleet()['counts']['expected_offline']);
        $this->assertTrue(DeviceStatus::fleet()['ok']);
    }

    public function test_prune_keeps_thirty_days_and_a_cap_per_device(): void
    {
        $device = Device::factory()->create();
        DeviceEvent::create(['device_id' => $device->id, 'kind' => 'state', 'data' => ['to' => 'playing'], 'created_at' => now()->subDays(31)]);
        DeviceEvent::create(['device_id' => $device->id, 'kind' => 'state', 'data' => ['to' => 'standby'], 'created_at' => now()->subDay()]);

        $this->assertSame(1, DeviceEvents::prune());
        $this->assertSame(1, DeviceEvent::count());
    }

    public function test_home_assistant_gets_a_connectivity_and_a_problem_entity_per_device(): void
    {
        $device = Device::factory()->create(['device_name' => 'Hob']);

        $entities = (new \App\Domain\HomeAssistant\EntityCatalog)->all();

        $connected = $entities["binary_sensor/remoment_device_{$device->id}_connectivity"]['config'];
        $this->assertSame("remoment/player/{$device->id}/status", $connected['state_topic']);
        $this->assertSame('connectivity', $connected['device_class']);
        $this->assertArrayHasKey("sensor/remoment_device_{$device->id}_problem", $entities);
    }
}
