<?php

namespace App\Domain\Library;

use App\Domain\Library\SmartPlaylist\SmartPlaylistBuilder;
use App\Models\Device;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Listening modes: the mood playlists (`playlists.kind = mood`, catalogue in Moods) as the listening-modes API and the
 * web Library page show them. A mood is a smart playlist over what the audio analysis knows of the own files, so this
 * class only reads them: the key of a seeded mood is its slug (`focus`), of a mood made by hand its playlist id.
 * Not to be confused with a device's `modes` (shuffle/repeat/liked) or `PlaylistMode`.
 *
 * Moods only match analysed own files, so one with fewer than MIN_TRACKS matches is left out instead of offering a
 * playlist of two songs.
 */
final class ListeningModes
{
    /** Tracks a mode needs before it is offered. */
    public const MIN_TRACKS = 5;

    /** Tracks a custom (filter) selection plays. */
    public const LIMIT = 100;

    /** Modes read the audio analysis, which only the own files have: always the Local scope, whatever leads the library. */
    private const SCOPE = SmartPlaylistBuilder::MOOD_SCOPE;

    private const TTL = 600;

    /**
     * Key => the mood playlist's id, name, description, icon, colour, refresh and definition.
     *
     * @return array<string, array{id: int, name: string, description: string, icon: string|null, color: string|null, refresh: string, definition: array}>
     */
    public static function all(): array
    {
        $modes = [];
        foreach (Playlist::query()->where('source', 'smart')->where('kind', 'mood')->orderBy('id')->get() as $playlist) {
            $definition = SmartPlaylistBuilder::normalize($playlist->rules);
            $modes[$playlist->moodKey()] = [
                'id' => $playlist->id,
                'name' => $playlist->name,
                'description' => (string) $playlist->description,
                'icon' => $playlist->icon,
                'color' => $playlist->color,
                'refresh' => $definition['refresh'],
                'definition' => $definition,
            ];
        }

        return $modes;
    }

    /** @return array{id: int, name: string, description: string, icon: string|null, color: string|null, refresh: string, definition: array}|null */
    public static function find(mixed $key): ?array
    {
        return is_string($key) ? (self::all()[$key] ?? null) : null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_map('strval', array_keys(self::all()));
    }

    /**
     * The modes the library can serve now, each with how many tracks it would play (cached a few minutes, per set of rules).
     *
     * @return array<string, array{key: string, id: int, name: string, description: string, icon: string|null, color: string|null, refresh: string, track_count: int}>
     */
    public static function available(): array
    {
        $all = self::all();
        $counts = Cache::remember('listening-modes:counts:'.md5(json_encode(array_map(fn (array $m) => [$m['id'], $m['definition']], $all))), self::TTL, fn () => array_map(
            fn (array $mode) => SmartPlaylistBuilder::count($mode['definition'], self::SCOPE),
            $all,
        ));

        $available = [];
        foreach ($all as $key => $mode) {
            $matches = $counts[$key] ?? 0;
            if ($matches >= self::MIN_TRACKS) {
                $available[$key] = [
                    'key' => (string) $key, 'id' => $mode['id'], 'name' => $mode['name'], 'description' => $mode['description'],
                    'icon' => $mode['icon'], 'color' => $mode['color'], 'refresh' => $mode['refresh'],
                    'track_count' => min($matches, $mode['definition']['limit'] ?? SmartPlaylistBuilder::MAX_LIMIT),
                ];
            }
        }

        return $available;
    }

    /**
     * The tracks a mode plays: a fresh pick in the mood's own order (random for the seeded ones), capped at its limit,
     * limited to what $device can play when given.
     *
     * @return Builder<Track>
     */
    public static function tracks(string $key, ?Device $device = null): Builder
    {
        $definition = self::find($key)['definition'] ?? throw new \InvalidArgumentException("Unknown listening mode {$key}");

        $query = SmartPlaylistBuilder::query($definition, self::SCOPE);
        if ($device !== null) {
            LibraryPlayback::playableTracks($query, $device);
        }

        return SmartPlaylistBuilder::order($query, $definition['sort'])->limit($definition['limit'] ?? SmartPlaylistBuilder::MAX_LIMIT);
    }

    /**
     * A custom mode: up to LIMIT random tracks that meet a sound filter (SoundFilter::criteria()), own analysed files only,
     * limited to what $device can play when given.
     *
     * @return Builder<Track>
     */
    public static function customTracks(array $criteria, ?Device $device = null): Builder
    {
        $query = SmartPlaylistBuilder::query(SmartPlaylistBuilder::defaults(), self::SCOPE);
        SoundFilter::apply($query, $criteria);
        if ($device !== null) {
            LibraryPlayback::playableTracks($query, $device);
        }

        return $query->inRandomOrder()->limit(self::LIMIT);
    }
}
