<?php

namespace App\Domain\Device;

use App\Integrations\Contracts\MediaControlsInterface;
use App\Models\Device;
use App\Models\Room;

/** What the fleet table does to a selection of devices. Each returns `[done, failed]` counts; one failure never stops the rest. */
final class DeviceBulk
{
    /** @param  list<int>  $ids  @return array{done: int, failed: int} */
    public static function standby(array $ids): array
    {
        return self::each($ids, function (Device $device) {
            $driver = $device->driver;
            if (!method_exists($driver, 'standby')) {
                return false;
            }
            $driver->standby();
        });
    }

    /** @param  list<int>  $ids  @return array{done: int, failed: int} */
    public static function pause(array $ids): array
    {
        return self::each($ids, function (Device $device) {
            $driver = DeviceRouting::driverFor($device, MediaControlsInterface::class);
            if (!$driver instanceof MediaControlsInterface) {
                return false;
            }
            $driver->pause();
        });
    }

    /** @param  list<int>  $ids  @return array{done: int, failed: int} */
    public static function hide(array $ids, bool $hidden = true): array
    {
        $done = Device::whereIn('id', $ids)->update(['hidden' => $hidden]);

        return ['done' => $done, 'failed' => 0];
    }

    /** Admin: asks the listener manager to restart these listeners. @param  list<int>  $ids  @return array{done: int, failed: int} */
    public static function restartListeners(array $ids): array
    {
        return self::each($ids, function (Device $device) {
            DeviceDiagnostics::restartListener($device);
        });
    }

    /** Puts the devices in the room (keeping the room's other members), or takes them out of any room when `$room` is null. @param  list<int>  $ids  @return array{done: int, failed: int} */
    public static function assignRoom(array $ids, ?Room $room): array
    {
        $done = Device::whereIn('id', $ids)->update(['room_id' => $room?->id]);

        return ['done' => $done, 'failed' => 0];
    }

    /** @param  list<int>  $ids */
    private static function each(array $ids, \Closure $do): array
    {
        $done = $failed = 0;

        foreach (Device::whereIn('id', $ids)->get() as $device) {
            try {
                $do($device) === false ? null : $done++;
            } catch (\Throwable) {
                $failed++;
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }
}
