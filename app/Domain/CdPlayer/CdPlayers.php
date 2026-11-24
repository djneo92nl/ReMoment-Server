<?php

namespace App\Domain\CdPlayer;

use App\Domain\Node\NodeJobs;
use App\Domain\Radio\Relay\IcecastStatus;
use App\Domain\Ripper\Rips;
use App\Domain\Storage\StreamUrl;
use App\Models\Client;
use App\Models\NodeJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The CD player as a stream source (docs/architecture/node-ripper.md, "CD player"): one source per node whose `ripper`
 * role is switched on and that says it can play (`capabilities.ripper.playback`). The node plays the disc in its drive
 * from a track with ffmpeg and pushes MP3 to the Icecast mount `cd-{node id}.mp3`; any speaker with `stream_url` plays
 * that URL. Same shape as the line-in (`LineIns`): the cache holds demand for the idle stop, the node jobs `cd.start`
 * and `cd.stop` do the work. The drive is shared with ripping, so the node refuses one while the other runs.
 */
final class CdPlayers
{
    private const WANTED_KEY = 'cd_player:wanted';

    /** @return Collection<int, Client> approved nodes with the ripper role on that can play the disc */
    public static function nodes(): Collection
    {
        return Client::query()->where('kind', 'node')->where('status', 'approved')->orderBy('id')->get()
            ->filter(fn (Client $c) => in_array('ripper', $c->activeRoles(), true) && ($c->capabilities['ripper']['playback'] ?? false) === true)->values();
    }

    public static function find(int $nodeId): ?Client
    {
        return self::nodes()->firstWhere('id', $nodeId);
    }

    public static function mount(Client $node): string
    {
        return "cd-{$node->id}.mp3";
    }

    /** The address a speaker pulls: the host of the other stream addresses on the Icecast port. */
    public static function url(Client $node): string
    {
        $host = parse_url(StreamUrl::base(), PHP_URL_HOST) ?: '127.0.0.1';

        return 'http://'.(str_contains($host, ':') ? "[$host]" : $host).':'.config('radio_relay.icecast.port').'/'.self::mount($node);
    }

    public static function title(Client $node, ?int $track = null): string
    {
        return $track ? "CD · track {$track}" : 'CD';
    }

    public static function label(Client $node): string
    {
        return 'CD player on '.($node->name ?: "node #{$node->id}");
    }

    public static function online(Client $node): bool
    {
        return $node->last_seen_at !== null && $node->last_seen_at->gt(now()->subSeconds((int) config('alerts.node_offline_seconds', 90)));
    }

    /**
     * The tracks of a disc from its TOC string ("first last leadout offset1 ... offsetN", offsets in CD frames, 75 a
     * second): number and length in seconds. Empty for a string that is not a TOC.
     *
     * @return list<array{number: int, seconds: int}>
     */
    public static function tracksFromToc(?string $toc): array
    {
        $parts = $toc === null ? [] : preg_split('/\s+/', trim($toc));
        if (count($parts) < 4 || array_filter($parts, fn ($p) => !ctype_digit($p)) !== []) {
            return [];
        }

        [$first, $last, $leadout] = [(int) $parts[0], (int) $parts[1], (int) $parts[2]];
        $offsets = array_map('intval', array_slice($parts, 3));
        if ($first < 1 || $last < $first || count($offsets) !== $last - $first + 1) {
            return [];
        }

        $tracks = [];
        foreach ($offsets as $i => $offset) {
            $end = $offsets[$i + 1] ?? $leadout;
            $tracks[] = ['number' => $first + $i, 'seconds' => max(0, intdiv($end - $offset, 75))];
        }

        return $tracks;
    }

    /** @return array<string, mixed> */
    public static function describe(Client $node, ?IcecastStatus $icecast = null): array
    {
        $mounts = ($icecast ?? new IcecastStatus)->mounts();
        $mount = self::mount($node);
        $role = $node->node_status['roles']['ripper'] ?? null;
        $disc = Rips::describeNode($node)['disc'] ?? null;

        return [
            'id' => $node->id,
            'name' => self::label($node),
            'node_name' => $node->name,
            'title' => self::title($node),
            'mount' => $mount,
            'url' => self::url($node),
            'node_online' => self::online($node),
            'node_state' => is_array($role) ? ($role['state'] ?? 'unknown') : 'unknown',
            'detail' => is_array($role) ? ($role['detail'] ?? null) : null,
            'disc' => $disc === null ? null : ['present' => $disc['present'], 'audio' => $disc['audio'], 'tracks' => self::tracksFromToc($disc['toc'] ?? null), 'checked_at' => $disc['checked_at']],
            'live' => isset($mounts[$mount]),
            'listeners' => $mounts[$mount]['listeners'] ?? 0,
            'track' => self::wanted()[$node->id]['track'] ?? null,
            'device_ids' => array_values(self::wanted()[$node->id]['devices'] ?? []),
        ];
    }

    /** @return array<int, array{at: int, track: ?int, devices: list<int>, idle_since: ?int}> */
    private static function wanted(): array
    {
        return Cache::get(self::WANTED_KEY, []);
    }

    public static function anyWanted(): bool
    {
        return self::wanted() !== [];
    }

    /** Remembers that a device was told to play this CD (demand for the idle stop). */
    public static function addTarget(Client $node, int $deviceId): void
    {
        $wanted = self::wanted();
        $entry = $wanted[$node->id] ?? ['at' => 0, 'track' => null, 'devices' => [], 'idle_since' => null];
        $entry['at'] = now()->timestamp;
        $entry['idle_since'] = null;
        $entry['devices'] = array_values(array_unique([...$entry['devices'], $deviceId]));
        $wanted[$node->id] = $entry;
        Cache::put(self::WANTED_KEY, $wanted, now()->addDay());
    }

    private static function setTrack(Client $node, ?int $track): void
    {
        $wanted = self::wanted();
        $entry = $wanted[$node->id] ?? ['at' => now()->timestamp, 'track' => null, 'devices' => [], 'idle_since' => null];
        $entry['track'] = $track;
        $wanted[$node->id] = $entry;
        Cache::put(self::WANTED_KEY, $wanted, now()->addDay());
    }

    private static function forget(int $nodeId): void
    {
        $wanted = self::wanted();
        unset($wanted[$nodeId]);
        Cache::put(self::WANTED_KEY, $wanted, now()->addDay());
    }

    private static function pending(Client $node, string $type): bool
    {
        NodeJobs::sweep($node);

        return NodeJob::where('client_id', $node->id)->where('type', $type)->whereIn('state', ['queued', 'accepted', 'running'])->exists();
    }

    /**
     * Asks the node to play the disc from `$track` (null: the first) and waits until the mount has a source, or the time
     * is up. The same track on a mount that is live needs no job; another track while it is live restarts the node's
     * ffmpeg and gives it `cd_player.switch_wait_seconds` to switch. False when it never came.
     */
    public static function ensureLive(Client $node, ?int $track = null, ?int $seconds = null, ?IcecastStatus $icecast = null): bool
    {
        $icecast ??= new IcecastStatus;
        $mount = self::mount($node);
        $live = $icecast->isLive($mount);
        $current = self::wanted()[$node->id]['track'] ?? null;
        $same = $live && ($track ?? $current) === $current;

        if (!$same && !self::pending($node, 'cd.start')) {
            NodeJobs::create($node, 'cd.start', ['mount' => $mount] + ($track !== null ? ['track' => $track] : []));
        }
        if (!$same) {
            self::setTrack($node, $track);
        }

        if ($live && !$same) {
            sleep((int) config('cd_player.switch_wait_seconds'));

            return true;
        }

        $deadline = microtime(true) + ($seconds ?? (int) config('cd_player.live_wait_seconds'));

        do {
            if ($icecast->isLive($mount)) {
                return true;
            }

            usleep(500_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public static function stop(Client $node): void
    {
        if (!self::pending($node, 'cd.stop')) {
            NodeJobs::create($node, 'cd.stop');
        }
        self::forget($node->id);
    }

    /**
     * Stops CDs nobody listens to: a live mount with no listener for `cd_player.idle_seconds`, or one that has not
     * come up for that long after it was asked for. Scheduled every minute while something is wanted.
     *
     * @return list<int> node ids stopped
     */
    public static function sweep(?IcecastStatus $icecast = null): array
    {
        $mounts = ($icecast ?? new IcecastStatus)->mounts();
        $idle = (int) config('cd_player.idle_seconds');
        $stopped = [];

        foreach (self::wanted() as $nodeId => $entry) {
            $node = Client::find($nodeId);
            if ($node === null || !in_array('ripper', $node->activeRoles(), true)) {
                self::forget($nodeId);

                continue;
            }

            $mount = self::mount($node);

            if (isset($mounts[$mount]) && $mounts[$mount]['listeners'] > 0) {
                self::markIdle($nodeId, null);

                continue;
            }

            $since = isset($mounts[$mount]) ? ($entry['idle_since'] ?? now()->timestamp) : $entry['at'];

            if (isset($mounts[$mount]) && $entry['idle_since'] === null) {
                self::markIdle($nodeId, $since);
            }

            if (now()->timestamp - $since >= $idle) {
                self::stop($node);
                $stopped[] = $nodeId;
            }
        }

        return $stopped;
    }

    private static function markIdle(int $nodeId, ?int $since): void
    {
        $wanted = self::wanted();
        if (isset($wanted[$nodeId])) {
            $wanted[$nodeId]['idle_since'] = $since;
            Cache::put(self::WANTED_KEY, $wanted, now()->addDay());
        }
    }
}
