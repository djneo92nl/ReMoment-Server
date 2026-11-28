<?php

namespace App\Domain\Device;

use App\Models\Device;

/**
 * Every capability the server knows, with whether this device has it and why (or why not), for
 * `GET /api/devices/{id}/capabilities` and the technical page. `verified` is null until a household marks a feature
 * as working on its hardware (the feature catalogue); nothing here claims hardware verification.
 */
final class DeviceCapabilityReasons
{
    private const DYNAMIC = [
        'source_controls' => 'The active source has controls a transport can deliver (control profiles).',
        'move_playback' => 'Something movable plays now.',
        'sync_group' => 'The device can follow a leader in a sync group.',
        'sub_devices' => 'A sub device is linked to this host.',
    ];

    /** @return list<array{name: string, supported: bool, reason: string, contract: ?string, verified: ?bool}> */
    public static function for(Device $device): array
    {
        $have = DeviceCapabilities::for($device);
        $driver = (string) $device->device_driver;
        $rows = [];

        foreach (Capabilities::sort([...Capabilities::names(), ...array_keys(self::DYNAMIC)]) as $name) {
            $contract = Capabilities::contractFor($name);
            $supported = in_array($name, $have, true);
            $rows[] = [
                'name' => $name,
                'supported' => $supported,
                'reason' => self::reason($device, $name, $contract, $supported, $driver),
                'contract' => $contract ? class_basename($contract) : null,
                'verified' => null,
            ];
        }

        return $rows;
    }

    private static function reason(Device $device, string $name, ?string $contract, bool $supported, string $driver): string
    {
        if (isset(self::DYNAMIC[$name])) {
            return $supported ? self::DYNAMIC[$name] : 'Not now: '.lcfirst(self::DYNAMIC[$name]);
        }
        if ($name === 'library_playback') {
            return $supported ? 'The library can be played on it by DLNA or Spotify.' : 'No way to play the library on it (no DLNA or Spotify path).';
        }

        $implements = $contract && $driver !== '' && class_exists($driver) && is_a($driver, $contract, true);

        if ($supported) {
            return $implements ? 'The driver implements '.class_basename($contract).'.' : 'Provided by what the device is routed to (a sub device or Spotify).';
        }
        if (!$implements) {
            return 'The driver does not implement '.class_basename((string) $contract).'.';
        }
        if (!HardwareFeatures::allows($device, $name)) {
            return 'The driver can, but this model has no hardware for it.';
        }
        if ($name === 'battery') {
            return 'No battery level has been reported yet.';
        }

        return 'The driver implements it, but the player did not register it.';
    }
}
