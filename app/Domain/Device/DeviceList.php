<?php

namespace App\Domain\Device;

use App\Domain\SubDevices\DeviceLinks;
use App\Models\Device;
use Illuminate\Support\Collection;

/** The devices `/devices` lists (and the fleet table), in the order the page shows them. */
final class DeviceList
{
    /**
     * The Spotify virtual device is hidden while Spotify plays on a mapped speaker; a device joined to a host in the
     * list is shown on the host's card, and so is a sub device that cannot be controlled by itself.
     *
     * @return Collection<int, Device> playing first, then paused, standby, the rest
     */
    public static function visible(bool $showHidden = false): Collection
    {
        return DeviceLinks::withoutNestedSubDevices(MultiRoomGroups::withoutListeners(SpotifyRouting::visible(
            Device::with('room')->get()->filter(fn (Device $device) => !$device->hidden || $showHidden)
        )))->sortByDesc(fn ($d) => match ($d->state) {
            State::Playing => 3,
            State::Paused => 2,
            State::Standby => 1,
            default => 0,
        })->values();
    }

    public static function hiddenCount(): int
    {
        return Device::where('hidden', true)->count();
    }
}
