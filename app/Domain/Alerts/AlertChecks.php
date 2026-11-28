<?php

namespace App\Domain\Alerts;

use App\Domain\Backup\BackupStatus;
use App\Domain\Device\DeviceCache;
use App\Domain\Device\DeviceListeners;
use App\Domain\Device\State;
use App\Domain\Health\ExternalServices;
use App\Domain\Health\Heartbeat;
use App\Domain\Health\QueueInspector;
use App\Domain\Manager\ManagerClient;
use App\Domain\Manager\ManagerException;
use App\Domain\Profile\Profile;
use App\Models\Alert;
use App\Models\Device;
use App\Models\StorageLocation;
use Carbon\CarbonInterval;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Turns the conditions the health page detects into alerts: raises when one starts, resolves when it ends
 * (alerts:check, every minute). Reads caches and cheap probes only, and a failing check is logged and skipped,
 * so one broken check never stops the others or the scheduler. Thresholds: config/alerts.php.
 */
final class AlertChecks
{
    public function runAll(): void
    {
        foreach (['scheduler', 'queues', 'backup', 'storage', 'mounts', 'devices', 'nodes', 'rips', 'syncs', 'exposure'] as $check) {
            try {
                $this->{$check}();
            } catch (\Throwable $e) {
                Log::warning("Alert check {$check} failed: {$e->getMessage()}");
            }
        }
    }

    /** scheduler.silent: the scheduler heartbeat is stale or missing. Cheap, so the health page runs it too. */
    public function scheduler(): void
    {
        $last = Heartbeat::last(Heartbeat::SCHEDULER);
        $silent = $last === null || $last->diffInSeconds(now()) >= (int) config('alerts.scheduler_silent_seconds');

        if (!$silent) {
            Alerts::resolve('scheduler.silent');

            return;
        }

        Alerts::raise('scheduler.silent', '', 'critical', 'Scheduler is silent',
            $last ? 'The scheduler last beat '.$last->diffForHumans().'; nothing scheduled runs.' : 'The scheduler has never beaten; nothing scheduled runs.',
            data: ['last_beat' => $last?->toIso8601String()]);
    }

    /**
     * queue.stuck per queue, from two signals of the same condition (one alert per queue, `data.reason` says which):
     * the runner state `stuck` (no heartbeat: critical) and a lagging queue (the oldest waiting job passed the queue's
     * threshold with no progress, `config/queues.php`: warning). `ok` or `paused` resolves; `busy` and `unknown` leave a
     * heartbeat alert as it is, but a lag alert ends as soon as the queue no longer lags. A paused queue never raises.
     *
     * @param  list<array{queue: string, state: string, beat: ?\Illuminate\Support\Carbon, lagging?: bool, oldest_age?: ?int}>|null  $queues  default: the inspector's rows
     */
    public function queues(?array $queues = null): void
    {
        $queues ??= (new QueueInspector)->queues() ?? [];

        foreach ($queues as $row) {
            $queue = $row['queue'];

            if ($row['state'] === 'stuck') {
                Alerts::raise('queue.stuck', $queue, 'critical', "Queue {$queue} is stuck",
                    "The {$queue} queue has not run its heartbeat".(($row['beat'] ?? null) ? ' since '.$row['beat']->diffForHumans() : '').'; its worker is down or hung.',
                    data: ['queue' => $queue, 'reason' => 'heartbeat']);
            } elseif ($row['lagging'] ?? false) {
                $age = (int) ($row['oldest_age'] ?? 0);
                Alerts::raise('queue.stuck', $queue, 'warning', "Queue {$queue} is not progressing",
                    "The oldest job in the {$queue} queue has waited ".CarbonInterval::seconds($age)->cascade()->forHumans(['parts' => 2, 'short' => true]).' and nothing has finished since; check the worker or pause and resume the queue.',
                    data: ['queue' => $queue, 'reason' => 'lag', 'oldest_age' => $age]);
            } elseif (in_array($row['state'], ['ok', 'paused'], true)) {
                Alerts::resolve('queue.stuck', $queue);
            } elseif (Alert::active()->where('kind', 'queue.stuck')->where('key', $queue)->get()->contains(fn (Alert $a) => ($a->data['reason'] ?? null) === 'lag')) {
                Alerts::resolve('queue.stuck', $queue);   // busy or unknown, and the lag is over
            }
        }
    }

    /** network.exposed: APP_URL or a recent request looks public (warn only, docs/architecture/network-exposure.md). */
    public function exposure(): void
    {
        \App\Domain\Network\ExposureAlert::sweep();
    }

    /** backup.stale: no backup, or none newer than backup.stale_hours (BackupStatus). */
    public function backup(): void
    {
        $health = BackupStatus::health();

        if ($health['ok']) {
            Alerts::resolve('backup.stale');

            return;
        }

        Alerts::raise('backup.stale', '', 'warning', $health['last'] ? 'Backup is stale' : 'No backup exists',
            $health['last'] ? 'The last backup is from '.$health['last']->diffForHumans().'.' : 'No backup has been made yet.',
            data: ['last_backup' => $health['last']?->toIso8601String()]);
    }

    /** storage.unreachable per location (the probe of /settings/health), at most every storage_check_minutes. */
    public function storage(): void
    {
        // No storage locations without own files (Control).
        if (!Profile::allows('file_storage')) {
            return;
        }

        if (!Cache::add('alerts:storage-checked', true, now()->addMinutes((int) config('alerts.storage_check_minutes')))) {
            return;
        }

        $services = app(ExternalServices::class);
        $ids = [];
        foreach (StorageLocation::all() as $location) {
            $ids[] = (string) $location->id;
            $check = $services->probeStorage($location);
            if ($check->status === 'ok') {
                Alerts::resolve('storage.unreachable', (string) $location->id);
            } else {
                Alerts::raise('storage.unreachable', (string) $location->id, 'critical', "Storage {$location->name} is unreachable", $check->message,
                    data: ['location_id' => $location->id]);
            }
        }

        // A deleted location can no longer be unreachable.
        foreach (Alerts::active()->where('kind', 'storage.unreachable')->whereNotIn('key', $ids) as $orphan) {
            Alerts::resolve('storage.unreachable', $orphan->key);
        }
    }

    /**
     * mount.unavailable per NAS mount the Manager keeps (docs/architecture/manager.md, "SMB mount"): a mount that is switched
     * on but not mounted or not readable. Critical when it worked before (it disappeared), a warning when it never did.
     * A mount switched off on purpose, a removed mount and a manager that does not answer never raise or keep an alert:
     * without an answer nothing is known, so an active alert is left as it is.
     */
    public function mounts(): void
    {
        if (!Profile::allows('file_storage')) {
            return;
        }

        try {
            $manager = app(ManagerClient::class);
            if ($manager->token() === null) {
                return;
            }
            $mounts = $manager->mounts()['data'] ?? [];
        } catch (ManagerException) {
            return;
        }

        $names = [];
        foreach ($mounts as $mount) {
            $name = (string) $mount['name'];
            $names[] = $name;
            $state = (string) ($mount['state'] ?? 'inactive');

            if ($state === 'ok' || $state === 'inactive') {
                Alerts::resolve('mount.unavailable', $name);

                continue;
            }

            $lost = (bool) ($mount['lost'] ?? false);
            Alerts::raise('mount.unavailable', $name, $lost ? 'critical' : 'warning',
                $lost ? "NAS mount {$name} disappeared" : "NAS mount {$name} is not available",
                trim(($mount['error'] ?? 'The share is not available.').' //'.($mount['host'] ?? '?').'/'.($mount['share'] ?? '?').' at '.($mount['path'] ?? '?').'.'),
                data: ['mount' => $name, 'state' => $state, 'path' => $mount['path'] ?? null]);
        }

        // A removed mount can no longer be unavailable.
        foreach (Alerts::active()->where('kind', 'mount.unavailable')->whereNotIn('key', $names) as $orphan) {
            Alerts::resolve('mount.unavailable', $orphan->key);
        }
    }

    /**
     * device.offline (state unreachable for device_offline_minutes) and listener.down (no listener heartbeat for
     * listener_down_minutes). Each has to hold continuously for its threshold before it raises, and has to be gone
     * for resolve_after_minutes before it resolves, so a listener restart or a flapping device does not loop.
     */
    public function devices(): void
    {
        $raiseOffline = (int) config('alerts.device_offline_minutes');
        $raiseListener = (int) config('alerts.listener_down_minutes');

        foreach (Device::all() as $device) {
            try {
                $this->device($device, $raiseOffline, $raiseListener);
            } catch (\Throwable $e) {
                Log::warning("Alert check for device {$device->id} failed: {$e->getMessage()}");
            }
        }

        // A deleted device's alerts end with it.
        $ids = Device::pluck('id')->map(fn ($id) => (string) $id)->all();
        foreach (Alerts::active()->whereIn('kind', ['device.offline', 'listener.down', 'device.flapping', 'device.battery_low'])->whereNotIn('key', $ids) as $orphan) {
            Alerts::resolve($orphan->kind, $orphan->key);
        }
    }

    /** Ends sync targets whose node job was lost, expired or cancelled without a result, so the tray and the page do not hang. */
    public function syncs(): void
    {
        if (Profile::allows('file_storage')) {
            \App\Domain\Sync\Syncs::reconcile();
        }
    }

    /** node.offline: an approved node with a role switched on has sent no heartbeat for `alerts.node_offline_seconds` (90). */
    public function nodes(): void
    {
        $limit = (int) config('alerts.node_offline_seconds', 90);
        $ids = [];

        foreach (\App\Models\Client::where('kind', 'node')->where('status', 'approved')->get() as $node) {
            if ($node->activeRoles() === []) {
                continue;
            }
            $key = (string) $node->id;
            $ids[] = $key;
            $silent = $node->last_seen_at === null || $node->last_seen_at->diffInSeconds(now()) >= $limit;

            if ($silent) {
                Alerts::raise('node.offline', $key, 'warning', ($node->name ?? "Node #{$node->id}").' is offline',
                    'No heartbeat for '.($node->last_seen_at ? $node->last_seen_at->diffForHumans(null, true) : 'ever').'; its jobs wait.',
                    data: ['node_id' => $node->id]);
            } else {
                Alerts::resolve('node.offline', $key);
            }
        }

        foreach (Alerts::active()->where('kind', 'node.offline')->whereNotIn('key', $ids) as $orphan) {
            Alerts::resolve($orphan->kind, $orphan->key);
        }
    }

    /** rip.failed: a rip on a node failed, was lost or never picked up, in the last `ripper.alert_hours`; resolved when a later rip on that node succeeds or the hours pass. */
    public function rips(): void
    {
        \App\Domain\Ripper\Rips::checkAlerts();
    }

    private function device(Device $device, int $raiseOffline, int $raiseListener): void
    {
        $key = (string) $device->id;
        $name = $device->device_name;

        // A device that is meant to be off raises nothing, and what it raised before ends.
        if ($device->expected_offline) {
            foreach (['device.offline', 'listener.down', 'device.flapping', 'device.battery_low'] as $kind) {
                Alerts::resolve($kind, $key);
            }

            return;
        }

        $this->flapping($device, $key, $name);

        $offline = DeviceCache::getState($device->id) === State::Unreachable;
        $this->sustained('device.offline', $key, $offline, $raiseOffline,
            fn () => Alerts::raise('device.offline', $key, 'warning', "{$name} is offline", "{$name} has been unreachable for over {$raiseOffline} minutes.", $device->id),
        );

        $listening = DeviceListeners::supports($device) && DeviceListeners::for($device) !== null;
        $down = $listening && !DeviceCache::isListenerRunning($device->id);
        $this->sustained('listener.down', $key, $down, $raiseListener,
            fn () => Alerts::raise('listener.down', $key, 'warning', "{$name}'s listener is down", "No listener has reported for {$name} for over {$raiseListener} minutes, so its state and now playing are not updated.", $device->id),
        );
    }

    /** device.flapping: unreachable FLAP_LIMIT times in 24 hours. device.battery_low: at or under BATTERY_LOW and not charging. */
    private function flapping(Device $device, string $key, string $name): void
    {
        $flaps = \App\Domain\Device\DeviceStatus::flaps($device->id, now()->subDay());
        if ($flaps >= \App\Domain\Device\DeviceStatus::FLAP_LIMIT) {
            Alerts::raise('device.flapping', $key, 'warning', "{$name} keeps dropping", "{$name} became unreachable {$flaps} times in the last 24 hours: check its Wi-Fi or power.", $device->id);
        } else {
            Alerts::resolve('device.flapping', $key);
        }

        $battery = \App\Domain\Device\Cache\Battery::get($device->id);
        if ($battery && $battery->level <= \App\Domain\Device\DeviceStatus::BATTERY_LOW && !$battery->charging) {
            Alerts::raise('device.battery_low', $key, 'info', "{$name} is low on battery", "{$name} has {$battery->level}% battery left.", $device->id);
        } else {
            Alerts::resolve('device.battery_low', $key);
        }
    }

    /** Raises once `$bad` has held for `$minutes` in a row; resolves once it has been gone for resolve_after_minutes. */
    private function sustained(string $kind, string $key, bool $bad, int $minutes, \Closure $raise): void
    {
        $badSince = "alerts:{$kind}:{$key}:bad-since";
        $goodSince = "alerts:{$kind}:{$key}:good-since";

        if ($bad) {
            Cache::forget($goodSince);
            $since = Cache::add($badSince, now()->timestamp, 86400) ? now()->timestamp : (int) Cache::get($badSince);
            if (now()->timestamp - $since >= $minutes * 60) {
                $raise();
            }

            return;
        }

        Cache::forget($badSince);
        if (!Alerts::isActive($kind, $key)) {
            Cache::forget($goodSince);

            return;
        }

        $since = Cache::add($goodSince, now()->timestamp, 86400) ? now()->timestamp : (int) Cache::get($goodSince);
        if (now()->timestamp - $since >= (int) config('alerts.resolve_after_minutes') * 60) {
            Alerts::resolve($kind, $key);
            Cache::forget($goodSince);
        }
    }
}
