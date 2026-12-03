<?php

namespace App\Domain\Features;

use App\Domain\Device\Capabilities;
use App\Domain\Device\DeviceCapabilities;
use App\Models\Device;

/**
 * Layer A of the feature catalogue: every driver contract and the REST operations it enables. The catalogue lists
 * them with whether this device supports each one and why not, and invoking one goes through the REST API
 * (`ApiBridge`), so the API stays the single implementation. A contract test fails for a contract with no entry here
 * (a contract that deliberately has none is in NO_FEATURES).
 */
final class ContractMap
{
    /** Contracts that enable no operation of their own (the others are driven by them, or have their own page). */
    public const NO_FEATURES = ['library_playback', 'stream_url', 'queue', 'queue_add', 'queue_next', 'queue_remove', 'queue_move', 'radio_control', 'source_control', 'multi_room', 'network_settings', 'wireless_speakers', 'wired_speakers', 'battery', 'device_media_server', 'default_volume', 'regional_settings', 'power_timeouts', 'line_in_sensitivity'];

    /** @return array<string, list<array<string, mixed>>> capability => operations */
    public static function operations(): array
    {
        $button = fn (string $key, string $label, string $method, string $path, string $group, array $extra = []) => [
            'key' => $key, 'label' => $label, 'group' => $group, 'kind' => 'button', 'writable' => true, 'risk' => 'changes_state',
            'operation' => ['write' => ['method' => $method, 'path' => $path]],
        ] + $extra;
        $value = fn (string $key, string $label, string $kind, string $group, string $path, string $field, array $param, ?string $readPath = null, ?string $pointer = null, string $risk = 'changes_state') => [
            'key' => $key, 'label' => $label, 'group' => $group, 'kind' => $kind, 'writable' => true, 'readable' => $readPath !== null, 'risk' => $risk,
            'params' => ['value' => $param],
            'operation' => ['write' => ['method' => 'PUT', 'path' => $path, 'field' => $field]] + ($readPath ? ['read' => ['method' => 'GET', 'path' => $readPath, 'pointer' => $pointer]] : []),
        ];

        return [
            'media_controls' => array_map(
                fn (string $action) => $button("std.{$action}", ucfirst($action), 'POST', "devices/{device}/{$action}", 'Playback'),
                ['play', 'pause', 'stop', 'next', 'previous'],
            ),
            'volume_control' => [
                $value('std.volume', 'Volume', 'number', 'Sound', 'devices/{device}/volume', 'volume', ['type' => 'integer', 'min' => 0, 'max' => 100, 'step' => 1, 'required' => true], 'devices/{device}/volume', '/volume'),
                $value('std.mute', 'Mute', 'toggle', 'Sound', 'devices/{device}/mute', 'muted', ['type' => 'boolean', 'required' => true], 'devices/{device}/mute', '/muted'),
            ],
            'seek' => [[
                'key' => 'std.seek', 'label' => 'Seek to position (seconds)', 'group' => 'Playback', 'kind' => 'action', 'writable' => true, 'risk' => 'changes_state',
                'params' => ['position' => ['type' => 'integer', 'min' => 0, 'required' => true, 'label' => 'Seconds']],
                'operation' => ['write' => ['method' => 'PUT', 'path' => 'devices/{device}/seek']],
            ]],
            'shuffle' => [$value('std.shuffle', 'Shuffle', 'toggle', 'Playback', 'devices/{device}/shuffle', 'shuffle', ['type' => 'boolean', 'required' => true])],
            'repeat' => [$value('std.repeat', 'Repeat', 'select', 'Playback', 'devices/{device}/repeat', 'repeat', ['type' => 'enum', 'options' => ['off', 'all', 'one'], 'required' => true])],
            'like' => [$value('std.like', 'Like current track', 'toggle', 'Playback', 'devices/{device}/like', 'liked', ['type' => 'boolean', 'required' => true])],
            'power' => [$value('std.power', 'Power', 'toggle', 'Power', 'devices/{device}/power', 'on', ['type' => 'boolean', 'required' => true])],
            'sleep_timer' => [$value('std.sleep_timer', 'Sleep timer (minutes)', 'number', 'Power', 'devices/{device}/sleep-timer', 'minutes', ['type' => 'integer', 'min' => 0, 'required' => true])],
            'sound_adjustment' => [
                $value('std.bass', 'Bass', 'number', 'Sound', 'devices/{device}/sound-adjustment', 'bass', ['type' => 'integer', 'min' => -10, 'max' => 10, 'step' => 1, 'required' => true], 'devices/{device}/sound-adjustment', '/bass/value'),
                $value('std.treble', 'Treble', 'number', 'Sound', 'devices/{device}/sound-adjustment', 'treble', ['type' => 'integer', 'min' => -10, 'max' => 10, 'step' => 1, 'required' => true], 'devices/{device}/sound-adjustment', '/treble/value'),
                $value('std.loudness', 'Loudness', 'toggle', 'Sound', 'devices/{device}/sound-adjustment', 'loudness', ['type' => 'boolean', 'required' => true], 'devices/{device}/sound-adjustment', '/loudness'),
            ],
            'bluetooth' => [$value('std.bluetooth_discoverable', 'Bluetooth discoverable', 'toggle', 'Bluetooth', 'devices/{device}/bluetooth', 'discoverable', ['type' => 'boolean', 'required' => true], 'devices/{device}/bluetooth', '/discoverable')],
            'device_info' => [$value('std.name', 'Device name', 'text', 'Device', 'devices/{device}/info', 'name', ['type' => 'string', 'required' => true], 'devices/{device}/info', '/name')],
            'digits' => [[
                'key' => 'std.digits', 'label' => 'Send number keys', 'group' => 'Remote', 'kind' => 'action', 'writable' => true, 'risk' => 'changes_state',
                'params' => ['digits' => ['type' => 'string', 'required' => true, 'label' => 'Digits (1 to 8)']],
                'operation' => ['write' => ['method' => 'POST', 'path' => 'devices/{device}/digits']],
            ]],
            'remote_control' => [[
                'key' => 'std.key', 'label' => 'Press a remote key', 'group' => 'Remote', 'kind' => 'action', 'writable' => true, 'risk' => 'changes_state',
                'params' => ['key' => ['type' => 'string', 'required' => true, 'label' => 'Key (see GET /devices/{id}/keys)']],
                'operation' => ['write' => ['method' => 'POST', 'path' => 'devices/{device}/keys']],
            ]],
            'queue_jump' => [[
                'key' => 'std.queue_jump', 'label' => 'Jump in the queue', 'group' => 'Queue', 'kind' => 'action', 'writable' => true, 'risk' => 'changes_state',
                'params' => ['position' => ['type' => 'integer', 'min' => 1, 'max' => 100, 'required' => true, 'label' => 'Places ahead']],
                'operation' => ['write' => ['method' => 'POST', 'path' => 'devices/{device}/queue/jump']],
            ]],
            'queue_clear' => [$button('std.queue_clear', 'Clear the queue', 'DELETE', 'devices/{device}/queue', 'Queue')],
            'source_activation' => [[
                'key' => 'std.source', 'label' => 'Activate a source', 'group' => 'Sources', 'kind' => 'action', 'writable' => true, 'risk' => 'changes_state',
                'params' => ['source_id' => ['type' => 'string', 'required' => true, 'label' => 'Source id (see GET /devices/{id}/sources)']],
                'operation' => ['write' => ['method' => 'POST', 'path' => 'devices/{device}/sources/activate']],
            ]],
        ];
    }

    /** @return list<string> contracts (capabilities) the map knows, with or without operations */
    public static function covered(): array
    {
        return [...array_keys(self::operations()), ...self::NO_FEATURES];
    }

    /** @return list<FeatureDescriptor> every operation, with `supported` decided by the caller */
    public static function descriptorsFor(Device $device): array
    {
        $out = [];
        foreach (self::operations() as $capability => $rows) {
            foreach ($rows as $row) {
                $out[] = [$capability, FeatureDescriptor::fromArray($row + ['layer' => 'standard', 'source' => 'contract', 'verified' => 'untested'])];
            }
        }

        $have = DeviceCapabilities::for($device);

        return array_map(fn (array $pair) => $pair[1]->with(['spec' => ['capability' => $pair[0], 'supported' => in_array($pair[0], $have, true)]]), $out);
    }

    /** The capability names that have a contract and no entry in the map: the contract test asserts this is empty. */
    public static function missing(): array
    {
        $all = Capabilities::names();

        return array_values(array_diff($all, self::covered()));
    }
}
