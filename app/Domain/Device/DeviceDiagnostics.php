<?php

namespace App\Domain\Device;

use App\Domain\Developer\CallTimings;
use App\Domain\Device\Cache\Battery;
use App\Domain\Device\Cache\Modes;
use App\Domain\Device\Cache\MultiRoom;
use App\Domain\Device\Cache\Volume;
use App\Models\Device;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/**
 * Everything the technical page shows and `GET /api/admin/devices/{id}/diagnostics` returns
 * (docs/architecture/devices-pages.md), plus the admin actions behind the buttons.
 */
final class DeviceDiagnostics
{
    /** The calls worth showing on "Use this device": [capability needed or null, method, uri template, label]. */
    public const ENDPOINTS = [
        [null, 'GET', 'api/devices/{device}', 'Detail'],
        [null, 'GET', 'api/devices/{device}/status', 'Status'],
        [null, 'GET', 'api/devices/{device}/events', 'Events'],
        ['media_controls', 'POST', 'api/devices/{device}/{action}', 'Play, pause, stop, next, previous'],
        ['volume_control', 'PUT', 'api/devices/{device}/volume', 'Set volume'],
        ['volume_control', 'GET', 'api/devices/{device}/volume', 'Read volume'],
        ['queue', 'GET', 'api/devices/{device}/queue', 'Up next'],
        ['source_control', 'GET', 'api/devices/{device}/sources', 'Sources'],
        ['multi_room', 'GET', 'api/devices/{device}/multiroom', 'Multiroom'],
    ];

    /** @return array<string, mixed> */
    public static function for(Device $device): array
    {
        return [
            'device' => [
                'id' => $device->id,
                'uuid' => $device->uuid,
                'driver' => $device->device_driver,
                'driver_name' => $device->device_driver_name,
                'ip_address' => $device->ip_address,
                'ports' => DeviceDiagnose::ports($device),
                'created_at' => $device->created_at?->toIso8601String(),
            ],
            'status' => DeviceStatus::for($device),
            'meta' => self::meta($device),
            'cache' => self::cache($device),
            'ip_history' => self::ipHistory($device),
            'timings' => CallTimings::recent($device->id),
            'lint' => DriverLint::for($device),
            'capabilities' => DeviceCapabilityReasons::for($device),
        ];
    }

    /** @return list<array{key: string, value: string}> */
    public static function meta(Device $device): array
    {
        return $device->meta()->orderBy('key')->get()->map(fn ($m) => ['key' => $m->key, 'value' => (string) $m->value])->all();
    }

    /** @return array<string, mixed> the keys the server holds for the device and their values (null: not cached) */
    public static function cache(Device $device): array
    {
        $id = $device->id;
        $volume = Volume::getVolume($id);

        return [
            'state' => DeviceCache::hasState($id) ? DeviceCache::getState($id)?->value : null,
            'last_seen' => ($seen = DeviceCache::getLastSeen($id)) ? $seen->toIso8601String() : null,
            'listener_running' => DeviceCache::isListenerRunning($id),
            'now_playing' => DeviceCache::getNowPlaying($id)?->toArray(),
            'volume' => $volume === false ? null : $volume,
            'modes' => Modes::get($id)->toArray(),
            'battery' => Battery::get($id)?->toArray(),
            'multiroom' => MultiRoom::get($id)?->resolve($device),
            'listener_status' => ListenerStatus::get($id),
        ];
    }

    /** @return list<array{from: ?string, to: ?string, at: string}> newest first */
    public static function ipHistory(Device $device): array
    {
        return DeviceEvents::recent($device->id, ['ip_change'], null, 20)->map(fn ($e) => ['from' => $e->data['from'] ?? null, 'to' => $e->data['to'] ?? null, 'at' => $e->created_at->toIso8601String()])->all();
    }

    /** @return list<array{label: string, method: string, url: string, curl: string, mqtt?: string}> generated from the registered routes, so it cannot drift */
    public static function useThisDevice(Device $device, array $capabilities): array
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => [$r->uri(), $r->methods()])->all();
        $rows = [];

        foreach (self::ENDPOINTS as [$capability, $method, $template, $label]) {
            if ($capability !== null && !in_array($capability, $capabilities, true)) {
                continue;
            }
            if (!collect($uris)->contains(fn ($u) => $u[0] === $template && in_array($method, $u[1], true))) {
                continue;   // the route no longer exists: leave the row out rather than lie
            }
            $path = str_replace(['{device}', '{action}'], [(string) $device->id, 'pause'], $template);
            $url = url($path);
            $body = $method === 'PUT' ? " -H 'Content-Type: application/json' -d '{\"volume\": 25}'" : '';
            $rows[] = ['label' => $label, 'method' => $method, 'url' => $url, 'curl' => "curl -X {$method}{$body} {$url}"];
        }

        $rows[] = ['label' => 'MQTT', 'method' => 'SUB', 'url' => "remoment/player/{$device->id}/#", 'curl' => "mosquitto_sub -t 'remoment/player/{$device->id}/#' -v"];
        $rows[] = ['label' => 'MCP', 'method' => 'TOOL', 'url' => 'get_device / device_diagnostics', 'curl' => "device_id: {$device->id}"];

        return $rows;
    }

    // --- admin actions -----------------------------------------------------------------------------------------

    public static function restartListener(Device $device): void
    {
        ListenerStatus::requestRestart($device->id);
        DeviceEvents::record($device->id, 'listener', ['state' => 'restart_requested']);
    }

    /** Re-reads the sources and clears the cached values so the next read asks the device. @return array{sources: ?int} */
    public static function refresh(Device $device): array
    {
        $count = null;
        $driver = $device->driver;
        if ($driver instanceof \App\Integrations\Contracts\SourcesInterface) {
            $count = SourceSync::sync($device, $driver);
        }
        foreach (['volume', 'modes', 'battery', 'multiroom'] as $part) {
            Cache::forget("device:{$device->id}:{$part}");
        }

        return ['sources' => $count];
    }

    /** Looks the device up again on the network by its identifiers and moves it to the address found. @return array{found: bool, ip_address: ?string, changed: bool} */
    public static function rediscover(Device $device, ?\App\Services\NetworkDiscoveryService $discovery = null): array
    {
        $discovery ??= app(\App\Services\NetworkDiscoveryService::class);
        $persister = app(DiscoveredDevicePersister::class);

        foreach ($discovery->discoverAll() as $found) {
            if ($persister->known($found)?->id !== $device->id) {
                continue;
            }
            $changed = $found->ip_address !== $device->ip_address;
            if ($changed) {
                $device->update(['ip_address' => $found->ip_address]);   // the model hook logs the change and restarts the listener
            }

            return ['found' => true, 'ip_address' => $found->ip_address, 'changed' => $changed];
        }

        return ['found' => false, 'ip_address' => $device->ip_address, 'changed' => false];
    }
}
