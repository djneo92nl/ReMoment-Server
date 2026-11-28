<?php

namespace App\Domain\Device;

use App\Domain\Developer\CallTimings;
use App\Domain\Device\Cache\Battery;
use App\Models\Device;
use App\Models\DeviceEvent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The health of one device as a client wants it (GET /api/devices/{id}/status): state, listener, how long since
 * anything happened, uptime and flaps from the event log, latency of recent calls and one `problem`.
 * Derived on every read from the cache and the event log; nothing here is stored.
 */
final class DeviceStatus
{
    public const FLAP_LIMIT = 4;

    public const BATTERY_LOW = 15;

    /** @return array<string, mixed> */
    public static function for(Device $device): array
    {
        $state = DeviceCache::getState($device->id);
        $listener = ListenerStatus::get($device->id);
        $lastEvent = DeviceEvent::where('device_id', $device->id)->max('created_at');
        $flaps = self::flaps($device->id, now()->subDay());
        $battery = Battery::get($device->id)?->toArray();

        $status = [
            'device_id' => $device->id,
            'state' => $state?->value,
            'expected_offline' => (bool) $device->expected_offline,
            'last_seen' => $device->last_seen,
            'listener' => [
                'running' => DeviceCache::isListenerRunning($device->id),
                'state' => $listener['state'] ?? null,
                'since' => $listener['since'] ?? null,
                'failures' => $listener['failures'] ?? 0,
                'retry_at' => $listener['retry_at'] ?? null,
                'last_error' => $listener['last_error'] ?? null,
                'last_error_at' => $listener['last_error_at'] ?? null,
            ],
            'last_event_at' => $lastEvent ? CarbonImmutable::parse($lastEvent)->toIso8601String() : null,
            'uptime' => ['h24' => self::uptime($device->id, now()->subDay()), 'd7' => self::uptime($device->id, now()->subDays(7))],
            'flaps_24h' => $flaps,
            'latency_ms' => self::latency($device->id),
            'battery' => $battery,
        ];

        $status['problem'] = self::problem($device, $status);

        return $status;
    }

    /** @return array{code: string, message: string}|null */
    public static function problem(Device $device, array $status): ?array
    {
        if ($device->expected_offline) {
            return null;
        }

        $name = $device->device_name;
        $listener = $status['listener'];

        if ($status['state'] === State::Unreachable->value) {
            return ['code' => 'unreachable', 'message' => "{$name} does not answer."];
        }
        if (($listener['state'] ?? null) === ListenerStatus::RETRYING) {
            return ['code' => 'listener_retrying', 'message' => "The listener of {$name} is retrying (failure {$listener['failures']})."];
        }
        if (DeviceListeners::supports($device) && !$listener['running']) {
            return ['code' => 'listener_down', 'message' => "No listener is running for {$name}."];
        }
        if ($listener['last_error']) {
            return ['code' => 'listener_error', 'message' => "The listener of {$name} reports: {$listener['last_error']}"];
        }
        if ($status['flaps_24h'] >= self::FLAP_LIMIT) {
            return ['code' => 'flapping', 'message' => "{$name} dropped {$status['flaps_24h']} times in the last 24 hours."];
        }
        if (($status['battery']['level'] ?? null) !== null && $status['battery']['level'] <= self::BATTERY_LOW && !($status['battery']['charging'] ?? false)) {
            return ['code' => 'battery_low', 'message' => "{$name} has {$status['battery']['level']}% battery."];
        }

        return null;
    }

    /** Transitions to unreachable since `$since`. */
    public static function flaps(int $deviceId, CarbonInterface $since): int
    {
        return DeviceEvent::where('device_id', $deviceId)->where('kind', 'state')->where('created_at', '>=', $since)
            ->get()->filter(fn (DeviceEvent $e) => ($e->data['to'] ?? null) === State::Unreachable->value)->count();
    }

    /**
     * Share (0 to 100, one decimal) of the time since `$since` the device was reachable (any state but unreachable),
     * rebuilt from the state events. Null when the log cannot say (no state event up to now).
     */
    public static function uptime(int $deviceId, CarbonInterface $since): ?float
    {
        $before = DeviceEvent::where('device_id', $deviceId)->where('kind', 'state')->where('created_at', '<', $since)->orderByDesc('id')->first();
        $inside = DeviceEvent::where('device_id', $deviceId)->where('kind', 'state')->where('created_at', '>=', $since)->orderBy('id')->get();

        $current = $before?->data['to'] ?? $inside->first()?->data['from'] ?? null;
        $from = CarbonImmutable::instance($since);

        if ($current === null && $inside->isEmpty()) {
            return null;
        }

        // Without a known start, the window begins at the first event.
        if ($current === null) {
            $from = CarbonImmutable::instance($inside->first()->created_at);
            $current = $inside->first()->data['to'] ?? null;
            $inside = $inside->slice(1);
        }

        $up = 0.0;
        $cursor = $from;
        foreach ($inside as $event) {
            $at = CarbonImmutable::instance($event->created_at);
            if ($current !== State::Unreachable->value) {
                $up += $cursor->diffInSeconds($at);
            }
            $cursor = $at;
            $current = $event->data['to'] ?? $current;
        }
        $end = CarbonImmutable::now();
        if ($current !== State::Unreachable->value) {
            $up += $cursor->diffInSeconds($end);
        }

        $total = $from->diffInSeconds($end);

        return $total > 0 ? round(100 * $up / $total, 1) : null;
    }

    /**
     * One entry per hour, oldest first, for the strip on the technical page: `up` (any state but unreachable), `down`
     * (unreachable at the end of that hour) or `unknown` (no state event yet).
     *
     * @return list<string>
     */
    public static function strip(int $deviceId, int $hours = 168): array
    {
        $start = now()->startOfHour()->subHours($hours - 1);
        $events = DeviceEvent::where('device_id', $deviceId)->where('kind', 'state')->where('created_at', '>=', $start)->orderBy('id')->get();
        $state = DeviceEvent::where('device_id', $deviceId)->where('kind', 'state')->where('created_at', '<', $start)->orderByDesc('id')->first()?->data['to'] ?? null;

        $out = [];
        $i = 0;
        for ($h = 0; $h < $hours; $h++) {
            $end = $start->copy()->addHours($h + 1);
            while ($i < $events->count() && $events[$i]->created_at < $end) {
                $state = $events[$i]->data['to'] ?? $state;
                $i++;
            }
            $out[] = $state === null ? 'unknown' : ($state === State::Unreachable->value ? 'down' : 'up');
        }

        return $out;
    }

    /** @return array{p50: int, p95: int, samples: int}|null from the recorded driver calls (CallTimings), successes only */
    public static function latency(int $deviceId): ?array
    {
        $ms = collect(CallTimings::recent($deviceId))->where('ok', true)->pluck('ms')->sort()->values();
        if ($ms->isEmpty()) {
            return null;
        }

        $at = fn (float $p) => (int) $ms[(int) min($ms->count() - 1, floor($p * $ms->count()))];

        return ['p50' => $at(0.5), 'p95' => $at(0.95), 'samples' => $ms->count()];
    }

    /**
     * The fleet at a glance (GET /api/devices/health).
     *
     * @return array{ok: bool, total: int, counts: array<string, int>, problems: list<array<string, mixed>>}
     */
    public static function fleet(): array
    {
        $counts = ['playing' => 0, 'paused' => 0, 'standby' => 0, 'unreachable' => 0, 'expected_offline' => 0, 'problems' => 0];
        $problems = [];
        $devices = Device::where('hidden', false)->get();

        foreach ($devices as $device) {
            if ($device->expected_offline) {
                $counts['expected_offline']++;

                continue;
            }
            $status = self::for($device);
            $counts[$status['state'] ?? 'unreachable']++;
            if ($status['problem']) {
                $counts['problems']++;
                $problems[] = ['device_id' => $device->id, 'name' => $device->device_name] + $status['problem'];
            }
        }

        return ['ok' => $problems === [], 'total' => $devices->count(), 'counts' => $counts, 'problems' => $problems];
    }
}
