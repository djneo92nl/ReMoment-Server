<?php

namespace App\Domain\Library\SmartPlaylist;

use App\Domain\Library\LeadingSource;
use App\Domain\Library\LibrarySources;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns a smart playlist's rules into tracks.
 *
 * A definition is `{ match: all|any, rules: [{ field, operator, value }], sort, limit }`; the fields
 * are in SmartFields. The result is written to `playlist_track`, so playing, the API and the artwork
 * treat a smart playlist like any other. It covers what the leading source shows, without radio stubs.
 */
final class SmartPlaylistBuilder
{
    /** Sort key => label. */
    public const SORTS = [
        'random' => 'Random',
        'recently_added' => 'Recently added',
        'most_played' => 'Most played',
        'least_played' => 'Least played',
        'last_played' => 'Recently played',
        'newest' => 'Newest release',
        'oldest' => 'Oldest release',
        'name' => 'Track title',
    ];

    public const DEFAULT_LIMIT = 50;

    /** The most tracks a playlist keeps: the highest `limit`, and what "no limit" (`limit: null`) means. */
    public const MAX_LIMIT = 4000;

    /** `refresh`: when the selection is rewritten besides the daily job. */
    public const REFRESH_DAILY = 'daily';

    public const REFRESH_ON_PLAY = 'on_play';

    /** Moods read the audio analysis, which only the own files have: always the Local scope, whatever leads the library. */
    public const MOOD_SCOPE = 'local';

    public const MAX_RULES = 12;

    private const PLAYS = '(select count(*) from plays where plays.track_id = tracks.id)';

    private const RELEASED = '(select albums.released_at from albums where albums.id = tracks.album_id)';

    public static function defaults(): array
    {
        return ['match' => 'all', 'rules' => [], 'sort' => 'random', 'limit' => self::DEFAULT_LIMIT, 'refresh' => self::REFRESH_DAILY];
    }

    /** A definition with only known fields, operators and usable values: what is stored and queried. */
    public static function normalize(?array $definition): array
    {
        $definition ??= [];
        $rules = [];

        foreach (array_slice(array_values($definition['rules'] ?? []), 0, self::MAX_RULES) as $rule) {
            $field = SmartFields::find($rule['field'] ?? null);
            $operator = $rule['operator'] ?? null;
            if ($field === null || !is_string($operator) || !$field->hasOperator($operator)) {
                continue;
            }
            $value = $field->cleanValue($rule['value'] ?? null);
            if ($value === null) {
                continue;
            }
            $rules[] = ['field' => $field->key, 'operator' => $operator, 'value' => $value];
        }

        // `limit` is a cap, never a target: fewer matches give a shorter list. A null limit means no limit (up to MAX_LIMIT).
        $limit = !array_key_exists('limit', $definition) ? self::DEFAULT_LIMIT : ($definition['limit'] === null || $definition['limit'] === '' ? null : (int) $definition['limit']);

        return [
            'match' => ($definition['match'] ?? 'all') === 'any' ? 'any' : 'all',
            'rules' => $rules,
            'sort' => isset(self::SORTS[$definition['sort'] ?? '']) ? $definition['sort'] : 'random',
            'limit' => $limit === null ? null : ($limit >= 1 ? min($limit, self::MAX_LIMIT) : self::DEFAULT_LIMIT),
            'refresh' => ($definition['refresh'] ?? null) === self::REFRESH_ON_PLAY ? self::REFRESH_ON_PLAY : self::REFRESH_DAILY,
        ];
    }

    /** Every track the rules match, unsorted and unlimited; for what $scope shows (default: the leading source's). */
    public static function query(array $definition, ?string $scope = null): Builder
    {
        $definition = self::normalize($definition);

        $query = Track::query()->where(fn (Builder $q) => $q->whereNull('tracks.source')->orWhere('tracks.source', '!=', 'radio'));
        LibrarySources::tracks($query, LeadingSource::hidden($scope ?? LeadingSource::defaultScope()));

        if ($definition['rules'] !== []) {
            $any = $definition['match'] === 'any';
            $query->where(function (Builder $group) use ($definition, $any) {
                foreach ($definition['rules'] as $rule) {
                    $group->{$any ? 'orWhere' : 'where'}(fn (Builder $w) => SmartFields::find($rule['field'])->apply($w, $rule['operator'], $rule['value']));
                }
            });
        }

        return $query;
    }

    /** How many tracks the rules match, before the limit. */
    public static function count(array $definition, ?string $scope = null): int
    {
        return self::query($definition, $scope)->count();
    }

    /** The tracks the playlist gets: sorted, capped at the limit (MAX_LIMIT when there is none). */
    public static function tracks(array $definition, ?string $scope = null): Builder
    {
        $definition = self::normalize($definition);

        return self::order(self::query($definition, $scope), $definition['sort'])->limit($definition['limit'] ?? self::MAX_LIMIT);
    }

    /** Rewrites the playlist's tracks from its rules. Idempotent apart from random order. Returns the track count. */
    public static function refresh(Playlist $playlist): int
    {
        $ids = self::tracks($playlist->rules ?? [], $playlist->isMood() ? self::MOOD_SCOPE : null)->pluck('tracks.id');
        $now = now();

        DB::transaction(function () use ($playlist, $ids, $now) {
            DB::table('playlist_track')->where('playlist_id', $playlist->id)->delete();

            foreach ($ids->values()->chunk(500) as $chunk) {
                DB::table('playlist_track')->insert($chunk->map(fn ($id, $i) => [
                    'playlist_id' => $playlist->id,
                    'track_id' => $id,
                    'position' => $i,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            $playlist->forceFill(['refreshed_at' => $now])->save();
        });

        return $ids->count();
    }

    /** Orders a track query by one of SORTS (ties by id, so paging is stable except for `random`). */
    public static function order(Builder $query, string $sort): Builder
    {
        match ($sort) {
            'recently_added' => $query->orderByDesc('tracks.created_at')->orderByDesc('tracks.id'),
            'most_played' => $query->orderByRaw(self::PLAYS.' desc'),
            'least_played' => $query->orderByRaw(self::PLAYS.' asc'),
            'last_played' => $query->orderByRaw('(select max(plays.played_at) from plays where plays.track_id = tracks.id) desc'),
            'newest' => $query->orderByRaw(self::RELEASED.' desc'),
            'oldest' => $query->orderByRaw('CASE WHEN '.self::RELEASED.' IS NULL THEN 1 ELSE 0 END')->orderByRaw(self::RELEASED.' asc'),
            'name' => $query->orderBy('tracks.name'),
            default => $query->inRandomOrder(),
        };

        return $sort === 'random' ? $query : $query->orderBy('tracks.id');
    }

    /** @return Collection<int, Track> */
    public static function preview(array $definition, int $limit = 10, ?string $scope = null): Collection
    {
        return self::tracks($definition, $scope)->with('artist')->limit($limit)->get();
    }
}
