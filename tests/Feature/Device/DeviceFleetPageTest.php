<?php

namespace Tests\Feature\Device;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Livewire\DeviceEventsFeed;
use App\Livewire\DeviceFleet;
use App\Livewire\DeviceMatrix;
use App\Models\Device;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakePlayerDriver;
use Tests\TestCase;

class DeviceFleetPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakePlayerDriver::reset();
    }

    public function test_the_pages_render(): void
    {
        Device::factory()->inState(State::Playing)->create(['device_name' => 'Kitchen']);

        foreach (['/devices', '/devices/events', '/devices/matrix'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/devices')->assertSee('Kitchen')->assertSee('1 device');
    }

    public function test_playing_cards_share_a_row_in_pairs_and_an_odd_one_is_wider(): void
    {
        $half = 'min-[1440px]:col-span-3';
        $wide = 'lg:col-span-4';
        Device::factory()->create();
        $spans = fn (string $class) => substr_count(Livewire::test(DeviceFleet::class)->set('view', 'cards')->html(), $class);

        foreach ([1 => [0, 1], 2 => [2, 0], 3 => [2, 1]] as $playing => [$halves, $wides]) {
            DeviceCache::markListenerAlive(Device::factory()->inState(State::Playing)->create()->id);
            $this->assertSame($halves, $spans($half), "{$playing} playing: halves");
            $this->assertSame($wides, $spans($wide), "{$playing} playing: wide");
        }
    }

    public function test_the_summary_numbers_filter_and_the_table_shows_problems(): void
    {
        Device::factory()->inState(State::Playing)->create(['device_name' => 'Up']);
        Device::factory()->create(['device_name' => 'Down']);

        Livewire::test(DeviceFleet::class)
            ->assertSee('1 playing')->assertSee('1 unreachable')
            ->set('view', 'table')->assertSee('device-table', false)
            ->call('filterState', 'unreachable')->assertSee('Down')->assertDontSee('Up</a>', false)
            ->call('filterState', 'problems')->assertSee('Down')->assertSee('unreachable');
    }

    public function test_search_and_room_filters_and_grouping(): void
    {
        $room = Room::create(['name' => 'Kitchen']);
        Device::factory()->create(['device_name' => 'Hob', 'room_id' => $room->id]);
        Device::factory()->create(['device_name' => 'Sofa']);

        Livewire::test(DeviceFleet::class)->set('view', 'table')
            ->set('search', 'hob')->assertSee('Hob')->assertDontSee('Sofa')
            ->set('search', '')->set('room', (string) $room->id)->assertSee('Hob')->assertDontSee('Sofa')
            ->set('room', '')->set('view', 'cards')->set('byRoom', true)->assertSee('room-group', false);
    }

    public function test_bulk_actions_on_a_selection(): void
    {
        $room = Room::create(['name' => 'Den']);
        $a = Device::factory()->create(['device_name' => 'A']);
        $b = Device::factory()->create(['device_name' => 'B']);

        Livewire::test(DeviceFleet::class)->set('view', 'table')
            ->set('selected', [$a->id, $b->id])->assertSee('2 selected')
            ->call('bulk', 'room', $room->id)->assertSee('2 done');
        $this->assertSame($room->id, $a->fresh()->room_id);

        Livewire::test(DeviceFleet::class)->set('selected', [$a->id])->call('bulk', 'hide');
        $this->assertTrue($a->fresh()->hidden);

        Livewire::test(DeviceFleet::class)->set('selected', [$b->id])->call('bulk', 'restart_listeners')->assertForbidden();
        $this->actingAs(User::factory()->create());
        Livewire::test(DeviceFleet::class)->set('selected', [$b->id])->call('bulk', 'restart_listeners')->assertSee('1 done');
    }

    public function test_the_matrix_can_show_only_the_differences(): void
    {
        Device::factory()->create(['device_name' => 'One']);
        Device::factory()->create(['device_name' => 'Two']);

        // Identical devices: no column differs.
        Livewire::test(DeviceMatrix::class)->assertSee('media controls')->set('onlyDifferences', true)->assertDontSee('media controls');
    }

    public function test_the_feed_filters_by_kind(): void
    {
        $device = Device::factory()->create(['device_name' => 'Hob']);
        \App\Domain\Device\DeviceEvents::record($device->id, 'listener_error', ['message' => 'boom']);
        \App\Domain\Device\DeviceEvents::record($device->id, 'ip_change', ['from' => 'a', 'to' => 'b']);

        Livewire::test(DeviceEventsFeed::class)->assertSee('boom')->assertSee('Hob')
            ->set('kinds', ['ip_change'])->assertDontSee('boom')->assertSee('a → b');
    }
}
