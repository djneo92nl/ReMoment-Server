<?php

namespace App\Domain\Device;

use App\Models\Device;
use App\Models\DeviceEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The persisted life of a device (docs/architecture/devices-pages.md): state changes, listener changes and errors,
 * address changes, stale detections, failed or slow commands and alerts. Written on transitions only, never per
 * heartbeat, pruned to KEEP_DAYS and KEEP_PER_DEVICE. A failure while writing never reaches the caller.
 */
final class DeviceEvents
{
    public const KINDS = ['state', 'listener', 'listener_error', 'ip_change', 'stale', 'command', 'alert'];

    public const KEEP_DAYS = 30;

    public const KEEP_PER_DEVICE = 2000;

    /** A command slower than this is worth a row. */
    public const SLOW_MS = 2000;

    /**
     * @param  array<string, mixed>  $data
     * @param  int|null  $dedupeSeconds  skip the row when the same kind and data was written this recently
     */
    public static function record(int $deviceId, string $kind, array $data = [], ?int $dedupeSeconds = null): ?DeviceEvent
    {
        try {
            if ($dedupeSeconds !== null && !Cache::add("device-events:{$deviceId}:{$kind}:".md5(json_encode($data)), 1, $dedupeSeconds)) {
                return null;
            }

            $event = DeviceEvent::create(['device_id' => $deviceId, 'kind' => $kind, 'data' => $data ?: null, 'created_at' => now()]);
            DeviceStatusPublisher::publish($deviceId);

            return $event;
        } catch (\Throwable $e) {
            Log::debug("Device event {$kind} for {$deviceId} not written: {$e->getMessage()}");

            return null;
        }
    }

    /** A driver call that failed or was slow (a fast success is not an event). */
    public static function command(int $deviceId, string $action, int $ms, ?string $error = null, string $source = 'api'): void
    {
        if ($error === null && $ms < self::SLOW_MS) {
            return;
        }

        self::record($deviceId, 'command', array_filter(['action' => $action, 'ms' => $ms, 'error' => $error ? mb_substr($error, 0, 300) : null, 'source' => $source], fn ($v) => $v !== null));
    }

    /**
     * Newest first.
     *
     * @param  list<string>|null  $kinds
     * @return Collection<int, DeviceEvent>
     */
    public static function recent(?int $deviceId = null, ?array $kinds = null, ?CarbonInterface $since = null, int $limit = 50, ?int $beforeId = null): Collection
    {
        return DeviceEvent::query()
            ->when($deviceId !== null, fn ($q) => $q->where('device_id', $deviceId))
            ->when($kinds, fn ($q) => $q->whereIn('kind', $kinds))
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->when($beforeId, fn ($q) => $q->where('id', '<', $beforeId))
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 200)))
            ->get();
    }

    /** The last event of a kind for a device, or null. */
    public static function last(int $deviceId, string $kind): ?DeviceEvent
    {
        return DeviceEvent::where('device_id', $deviceId)->where('kind', $kind)->orderByDesc('id')->first();
    }

    /** Rows older than KEEP_DAYS, then everything beyond KEEP_PER_DEVICE per device. Returns the rows removed. */
    public static function prune(): int
    {
        $removed = DeviceEvent::where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();

        foreach (DeviceEvent::query()->select('device_id')->groupBy('device_id')->havingRaw('count(*) > ?', [self::KEEP_PER_DEVICE])->pluck('device_id') as $deviceId) {
            $cut = DeviceEvent::where('device_id', $deviceId)->orderByDesc('id')->skip(self::KEEP_PER_DEVICE)->value('id');
            if ($cut) {
                $removed += DeviceEvent::where('device_id', $deviceId)->where('id', '<=', $cut)->delete();
            }
        }

        return $removed;
    }

    /**
     * A device with a running manager entry whose state key expired never sent `unreachable` (DeviceCache keys live an
     * hour). Marks those unreachable so MQTT and the UI agree, and logs `stale`. Returns the device ids marked.
     *
     * @return list<int>
     */
    public static function detectStale(): array
    {
        $marked = [];

        foreach (Device::all() as $device) {
            if (DeviceCache::hasState($device->id)) {
                continue;
            }

            $last = self::last($device->id, 'state');
            if ($last === null || ($last->data['to'] ?? null) === State::Unreachable->value) {
                continue;   // never seen up, or already known to be down
            }

            self::record($device->id, 'stale', ['silent_for' => (int) $last->created_at->diffInSeconds(now()), 'last_state' => $last->data['to'] ?? null]);
            DeviceCache::markUnreachable($device->id);
            $marked[] = $device->id;
        }

        return $marked;
    }
}
