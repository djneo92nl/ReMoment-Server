<?php

namespace App\Domain\Device;

use App\Domain\Developer\CallTimings;
use App\Integrations\Contracts\DeviceInfoInterface;
use App\Integrations\Contracts\VolumeControlInterface;
use App\Models\Device;

/**
 * "Why is it offline?": a ladder of checks that stops at the first failing rung and says what it means
 * (docs/architecture/devices-pages.md). Read-only: a TCP connect, one harmless read through the driver, then the
 * cache. Ports per brand are a first guess (marked unverified in the doc); a UPnP device's port comes from the URL
 * stored at discovery.
 */
final class DeviceDiagnose
{
    /** Driver namespace fragment => ports tried (first to answer wins). Unverified on hardware for brands other than B&O ASE. */
    private const PORTS = ['BangOlufsen' => [8080], 'Sonos' => [1400], 'Philips' => [1925, 1926], 'Cast' => [8009], 'Wiim' => [49152, 443, 80], 'Jellyfin' => [8096]];

    /** @var (\Closure(string, int, float): ?string)|null test hook: returns an error text, or null for connected */
    public static ?\Closure $connector = null;

    /** @return array{ok: bool, rungs: list<array{id: string, label: string, ok: ?bool, ms: ?int, detail: string}>, verdict: string} */
    public static function run(Device $device): array
    {
        $rungs = [];
        $failed = null;

        $step = function (string $id, string $label, \Closure $check) use (&$rungs, &$failed): void {
            if ($failed !== null) {
                $rungs[] = ['id' => $id, 'label' => $label, 'ok' => null, 'ms' => null, 'detail' => 'Skipped: an earlier check failed.'];

                return;
            }
            $started = microtime(true);
            [$ok, $detail] = $check();
            $rungs[] = ['id' => $id, 'label' => $label, 'ok' => $ok, 'ms' => (int) round((microtime(true) - $started) * 1000), 'detail' => $detail];
            if ($ok === false) {
                $failed = $id;
            }
        };

        $step('network', 'Address answers', fn () => self::network($device));
        $step('driver', 'Device answers the driver', fn () => self::driver($device));
        $step('listener', 'Listener is running', fn () => self::listener($device));
        $step('events', 'Events are flowing', fn () => self::events($device));
        $step('command', 'Last command worked', fn () => self::lastCommand($device));

        return ['ok' => $failed === null, 'rungs' => $rungs, 'verdict' => self::verdict($device, $failed)];
    }

    /** @return list<int> */
    public static function ports(Device $device): array
    {
        $upnp = $device->meta()->where('key', 'like', 'upnp%')->pluck('value')->map(fn ($u) => parse_url((string) $u, PHP_URL_PORT))->filter()->unique()->values()->all();
        if ($upnp !== []) {
            return array_map('intval', $upnp);
        }

        foreach (self::PORTS as $fragment => $ports) {
            if (str_contains((string) $device->device_driver, $fragment)) {
                return $ports;
            }
        }

        return [80];
    }

    /** @return array{0: ?bool, 1: string} */
    private static function network(Device $device): array
    {
        if (!$device->ip_address) {
            return [null, 'A virtual device has no address.'];
        }

        $errors = [];
        foreach (self::ports($device) as $port) {
            $error = (self::$connector ?? fn (string $host, int $port, float $timeout) => self::connect($host, $port, $timeout))($device->ip_address, $port, 2.0);
            if ($error === null) {
                return [true, "{$device->ip_address}:{$port} accepts connections."];
            }
            $errors[] = "{$port}: {$error}";
        }

        return [false, "{$device->ip_address} does not answer on port ".implode(', ', $errors).'. Check power, Wi-Fi and the address (it may have changed).'];
    }

    private static function connect(string $host, int $port, float $timeout): ?string
    {
        $socket = @fsockopen($host, $port, $code, $message, $timeout);
        if ($socket === false) {
            return $message ?: 'no connection';
        }
        fclose($socket);

        return null;
    }

    /** @return array{0: ?bool, 1: string} */
    private static function driver(Device $device): array
    {
        try {
            $driver = $device->driver;
        } catch (\Throwable $e) {
            return [false, 'The driver class cannot be loaded: '.$e->getMessage()];
        }

        try {
            if ($driver instanceof DeviceInfoInterface) {
                $driver->getDeviceInfo();

                return [true, 'The device answered a read of its info.'];
            }
            if ($driver instanceof VolumeControlInterface) {
                $driver->getVolume();

                return [true, 'The device answered a volume read.'];
            }
        } catch (\Throwable $e) {
            return [false, 'The device does not answer the driver: '.get_class($e).': '.$e->getMessage()];
        }

        return [null, 'This driver has no read-only call to try.'];
    }

    /** @return array{0: ?bool, 1: string} */
    private static function listener(Device $device): array
    {
        if (!DeviceListeners::supports($device)) {
            return [null, 'This driver has no listener.'];
        }

        if (DeviceCache::isListenerRunning($device->id)) {
            return [true, 'The listener heartbeat is fresh.'];
        }

        $status = ListenerStatus::get($device->id);

        return [false, $status ? "The listener is {$status['state']}".($status['reason'] ? ": {$status['reason']}" : '').($status['last_error'] ? " (last error: {$status['last_error']})" : '').'.' : 'No listener has reported yet.'];
    }

    /** @return array{0: ?bool, 1: string} */
    private static function events(Device $device): array
    {
        if (!DeviceListeners::supports($device)) {
            return [null, 'No listener, so no events are expected.'];
        }

        $seen = DeviceCache::getLastSeen($device->id);
        if (!$seen) {
            return [false, 'The listener has not reported anything for over an hour.'];
        }
        $age = (int) $seen->diffInSeconds(now());

        return $age > 600 ? [false, "Nothing reported for {$age} seconds."] : [true, "Last report {$age} seconds ago."];
    }

    /** @return array{0: ?bool, 1: string} */
    private static function lastCommand(Device $device): array
    {
        $last = CallTimings::recent($device->id)[0] ?? null;
        if (!$last) {
            return [null, 'No command was sent through the server yet.'];
        }

        return $last['ok'] ? [true, "{$last['action']} took {$last['ms']} ms."] : [false, "{$last['action']} failed at {$last['at']}."];
    }

    private static function verdict(Device $device, ?string $failed): string
    {
        return match ($failed) {
            null => 'Everything that can be checked from here works.',
            'network' => 'The device does not answer on the network: power, Wi-Fi, or a changed address. Try "Find again".',
            'driver' => 'The device is on the network but the driver cannot talk to it: restart the device, then the listener.',
            'listener' => 'The device answers, but its listener is not running: restart the listener.',
            'events' => 'The listener runs but reports nothing: restart the listener; if it persists the device stopped sending events.',
            'command' => 'Reading works but the last command failed: see the event log for the error.',
        };
    }
}
