<?php

namespace Tests\Feature\Api;

use App\Domain\Device\State;
use App\Domain\Device\VolumeLimits;
use App\Models\Device;
use App\Models\Room;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePlayerDriver;
use Tests\TestCase;

/** /api/rooms (docs/api/rooms.md): open like multiroom presets, one room per device, a volume maximum per room. */
class RoomApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakePlayerDriver::reset();
    }

    protected function tearDown(): void
    {
        FakePlayerDriver::reset();
        parent::tearDown();
    }

    public function test_rooms_are_open_without_any_token(): void
    {
        $this->postJson('/api/rooms', ['name' => 'Kitchen'])->assertCreated();
        $this->getJson('/api/rooms')->assertOk()->assertJsonPath('data.0.name', 'Kitchen');
    }

    public function test_create_trims_the_name_and_assigns_devices(): void
    {
        $a = Device::factory()->create(['device_name' => 'Hob']);
        $b = Device::factory()->create(['device_name' => 'Sink']);

        $this->postJson('/api/rooms', ['name' => ' Kitchen ', 'icon' => 'kitchen-set', 'max_volume' => 40, 'device_ids' => [$a->id, $b->id]])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Kitchen')
            ->assertJsonPath('data.max_volume', 40)
            ->assertJsonPath('data.device_ids', [$a->id, $b->id]);

        $this->assertSame(Room::first()->id, $a->fresh()->room_id);
    }

    public function test_a_device_is_in_one_room_and_moves_when_assigned_elsewhere(): void
    {
        $device = Device::factory()->create();
        $first = $this->postJson('/api/rooms', ['name' => 'A', 'device_ids' => [$device->id]])->json('data.id');
        $second = $this->postJson('/api/rooms', ['name' => 'B', 'device_ids' => [$device->id]])->json('data.id');

        $this->assertSame($second, $device->fresh()->room_id);
        $this->getJson("/api/rooms/{$first}")->assertJsonPath('data.device_ids', []);
    }

    public function test_update_replaces_the_devices_and_can_clear_the_maximum(): void
    {
        [$a, $b] = [Device::factory()->create(), Device::factory()->create()];
        $id = $this->postJson('/api/rooms', ['name' => 'Den', 'max_volume' => 30, 'device_ids' => [$a->id]])->json('data.id');

        $this->putJson("/api/rooms/{$id}", ['device_ids' => [$b->id], 'max_volume' => null])
            ->assertOk()
            ->assertJsonPath('data.device_ids', [$b->id])
            ->assertJsonPath('data.max_volume', null);

        $this->assertNull($a->fresh()->room_id);
    }

    public function test_delete_leaves_the_devices_roomless(): void
    {
        $device = Device::factory()->create();
        $id = $this->postJson('/api/rooms', ['name' => 'Gone', 'device_ids' => [$device->id]])->json('data.id');

        $this->deleteJson("/api/rooms/{$id}")->assertOk();

        $this->assertNull($device->fresh()->room_id);
        $this->assertSame(0, Room::count());
    }

    public function test_validation(): void
    {
        $this->postJson('/api/rooms', [])->assertStatus(422);
        $this->postJson('/api/rooms', ['name' => 'X', 'device_ids' => [999]])->assertStatus(422);
        $this->postJson('/api/rooms', ['name' => 'X', 'max_volume' => 101])->assertStatus(422);
        $this->postJson('/api/rooms', ['name' => 'X', 'icon' => 'Not An Icon'])->assertStatus(422);
        $this->getJson('/api/rooms/999')->assertNotFound();
    }

    public function test_the_room_maximum_caps_every_device_in_it(): void
    {
        $device = Device::factory()->inState(State::Playing)->create();
        $other = Device::factory()->create();
        $this->postJson('/api/rooms', ['name' => 'Bedroom', 'max_volume' => 35, 'device_ids' => [$device->id]]);

        $this->assertSame(35, VolumeLimits::capFor($device->fresh()));
        $this->assertNull(VolumeLimits::capFor($other));
        $this->putJson("/api/devices/{$device->id}/volume", ['volume' => 80])->assertOk()->assertJsonPath('volume', 35);
    }

    public function test_the_lower_of_device_and_room_limit_wins(): void
    {
        $device = Device::factory()->create();
        VolumeLimits::set($device, ['max' => 20]);
        $this->postJson('/api/rooms', ['name' => 'Loud', 'max_volume' => 60, 'device_ids' => [$device->id]]);

        $this->assertSame(20, VolumeLimits::capFor($device->fresh()));
    }

    public function test_room_volume_sets_every_device_within_its_limit(): void
    {
        $a = Device::factory()->create(['device_name' => 'A']);
        $b = Device::factory()->create(['device_name' => 'B']);
        $id = $this->postJson('/api/rooms', ['name' => 'Pair', 'max_volume' => 50, 'device_ids' => [$a->id, $b->id]])->json('data.id');

        $this->putJson("/api/rooms/{$id}/volume", ['volume' => 90])
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('set.0.volume', 50)
            ->assertJsonCount(2, 'set');
        $this->putJson("/api/rooms/{$id}/volume", ['volume' => 101])->assertStatus(422);
    }

    public function test_room_pause_pauses_every_device(): void
    {
        $a = Device::factory()->create();
        $id = $this->postJson('/api/rooms', ['name' => 'Quiet', 'device_ids' => [$a->id]])->json('data.id');

        $this->postJson("/api/rooms/{$id}/pause")->assertOk()->assertJsonPath('status', 'ok')->assertJsonCount(1, 'paused');
    }

    public function test_devices_name_their_room(): void
    {
        $device = Device::factory()->create();
        $loose = Device::factory()->create();
        $id = $this->postJson('/api/rooms', ['name' => 'Study', 'device_ids' => [$device->id]])->json('data.id');

        $this->getJson("/api/devices/{$device->id}")->assertJsonPath('data.room', ['id' => $id, 'name' => 'Study']);
        $this->getJson("/api/devices/{$loose->id}")->assertJsonPath('data.room', null);
    }
}
