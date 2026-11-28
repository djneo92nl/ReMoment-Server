<?php

namespace App\Domain\Rooms;

use App\Domain\Device\DeviceRouting;
use App\Domain\Device\DeviceVolume;
use App\Integrations\Contracts\MediaControlsInterface;
use App\Models\Device;
use App\Models\Room;
use Illuminate\Support\Collection;

/**
 * Rooms: named places in the house, one room per device (docs/architecture/rooms.md). `Livewire\RoomManager` (/rooms) and
 * `Api\RoomController` (docs/api/rooms.md) share this. Open to guests like multiroom presets: no admin token.
 */
class Rooms
{
    /** @return Collection<int, Room> */
    public static function all(): Collection
    {
        return Room::with('devices')->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @param  array{name: string, icon?: ?string, max_volume?: ?int, device_ids?: list<int|string>}  $data */
    public static function create(array $data): Room
    {
        $room = Room::create([
            'name' => trim($data['name']),
            'icon' => $data['icon'] ?? null,
            'max_volume' => $data['max_volume'] ?? null,
            'sort_order' => (int) Room::max('sort_order') + 1,
        ]);

        self::assign($room, $data['device_ids'] ?? []);

        return $room->load('devices');
    }

    /** @param  array{name?: string, icon?: ?string, max_volume?: ?int, sort_order?: int, device_ids?: list<int|string>}  $data */
    public static function update(Room $room, array $data): Room
    {
        if (isset($data['name'])) {
            $room->name = trim($data['name']);
        }
        foreach (['icon', 'max_volume'] as $key) {
            if (array_key_exists($key, $data)) {
                $room->{$key} = $data[$key];
            }
        }
        if (isset($data['sort_order'])) {
            $room->sort_order = (int) $data['sort_order'];
        }
        $room->save();

        if (isset($data['device_ids'])) {
            self::assign($room, $data['device_ids']);
        }

        return $room->load('devices');
    }

    public static function delete(Room $room): void
    {
        $room->delete();   // devices.room_id is set to null by the foreign key
    }

    /** The room's devices become exactly `$deviceIds`; a device moved from another room leaves it. @param  list<int|string>  $deviceIds */
    public static function assign(Room $room, array $deviceIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $deviceIds)));

        Device::where('room_id', $room->id)->whereNotIn('id', $ids)->update(['room_id' => null]);
        Device::whereIn('id', $ids)->update(['room_id' => $room->id]);
        $room->unsetRelation('devices');
    }

    /** Sets every device of the room to `$volume`, each held to its own limit (the room's maximum included). @return array{status: string, volume: int, set: list<array{id: int, name: string, volume: int}>, failed: list<array{id: int, name: string, message: string}>} */
    public static function setVolume(Room $room, int $volume): array
    {
        $set = $failed = [];

        foreach ($room->devices as $device) {
            try {
                $level = DeviceVolume::set($device, $volume);
                if ($level === null) {
                    continue;   // no volume control: not a failure
                }
                $set[] = ['id' => $device->id, 'name' => $device->device_name, 'volume' => $level];
            } catch (\Throwable $e) {
                $failed[] = ['id' => $device->id, 'name' => $device->device_name, 'message' => $e->getMessage()];
            }
        }

        return ['status' => self::status($set, $failed), 'volume' => $volume, 'set' => $set, 'failed' => $failed];
    }

    /** Pauses every device of the room that can. @return array{status: string, paused: list<array{id: int, name: string}>, failed: list<array{id: int, name: string, message: string}>} */
    public static function pause(Room $room): array
    {
        $paused = $failed = [];

        foreach ($room->devices as $device) {
            try {
                $driver = DeviceRouting::driverFor($device, MediaControlsInterface::class);
                if (!$driver instanceof MediaControlsInterface) {
                    continue;
                }
                $driver->pause();
                $paused[] = ['id' => $device->id, 'name' => $device->device_name];
            } catch (\Throwable $e) {
                $failed[] = ['id' => $device->id, 'name' => $device->device_name, 'message' => $e->getMessage()];
            }
        }

        return ['status' => self::status($paused, $failed), 'paused' => $paused, 'failed' => $failed];
    }

    /** The room as the API shows it. @return array{id: int, name: string, icon: ?string, sort_order: int, max_volume: ?int, device_ids: list<int>, devices: list<array{id: int, name: string}>} */
    public static function toArray(Room $room): array
    {
        $devices = $room->devices->sortBy('id')->values();

        return [
            'id' => $room->id,
            'name' => $room->name,
            'icon' => $room->icon,
            'sort_order' => $room->sort_order,
            'max_volume' => $room->max_volume,
            'device_ids' => $devices->pluck('id')->all(),
            'devices' => $devices->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->device_name])->all(),
        ];
    }

    /** @param list<mixed> $done @param list<mixed> $failed */
    private static function status(array $done, array $failed): string
    {
        return $failed === [] ? 'ok' : ($done === [] ? 'failed' : 'partial');
    }
}
