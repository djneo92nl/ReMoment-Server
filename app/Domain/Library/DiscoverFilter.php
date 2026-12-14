<?php

namespace App\Domain\Library;

use App\Models\Media\Album;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Albums the Discover shelves leave out (docs/frontend/discover.md): the ones hidden by hand (`albums.discover_hidden_at`) and the
 * seasonal ones out of season (`discover.seasonal`: a Christmas album is only suggested from late November to early January).
 * A seasonal album is recognised by a term in its name or by a genre; it stays in the library and on its own pages, only the
 * suggestions skip it. Apply `albums()` to a query that has the `albums` table, `tracks()` to one over `tracks`.
 */
final class DiscoverFilter
{
    /** Cache key of the shelves' version: hiding or showing an album bumps it, so the shelves change at once. */
    public const VERSION = 'discover:version';

    /** Hides an album from (or shows it on) the Discover shelves by hand. */
    public static function setHidden(Album $album, bool $hidden): void
    {
        $album->forceFill(['discover_hidden_at' => $hidden ? now() : null])->save();
        Cache::increment(self::VERSION) || Cache::forever(self::VERSION, 1);
    }

    /** Leaves out the hidden and out-of-season albums of a query over `albums`. */
    public static function albums(Builder $query, ?CarbonInterface $now = null): Builder
    {
        return $query->whereNotIn('albums.id', self::excluded($now));
    }

    /** Leaves out the tracks of hidden and out-of-season albums (a track with no album stays). */
    public static function tracks(Builder $query, ?CarbonInterface $now = null): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('tracks.album_id')->orWhereNotIn('tracks.album_id', self::excluded($now)));
    }

    /** The ids of the albums not to suggest now. */
    public static function excluded(?CarbonInterface $now = null): Builder
    {
        $now = CarbonImmutable::instance($now ?? now());

        return Album::query()->select('albums.id')->where(function (Builder $q) use ($now) {
            $q->whereNotNull('albums.discover_hidden_at');

            foreach (self::outOfSeason($now) as $season) {
                $q->orWhere(function (Builder $album) use ($season) {
                    foreach ((array) ($season['terms'] ?? []) as $term) {
                        $album->orWhere('albums.name', 'like', '%'.addcslashes($term, '%_\\').'%');
                    }
                    if (($season['genres'] ?? []) !== []) {
                        $album->orWhereHas('genreRelation', fn (Builder $g) => $g->whereIn('genres.name', $season['genres']));
                    }
                });
            }
        });
    }

    /** The configured seasons that are not on today. @return list<array{from: string, to: string, terms?: list<string>, genres?: list<string>}> */
    public static function outOfSeason(CarbonInterface $now): array
    {
        return array_values(array_filter((array) config('discover.seasonal'), fn (array $season) => !self::inSeason($season, $now)));
    }

    /** Whether `$now` is between the season's `from` and `to` (both "MM-DD"; `from` later than `to` wraps over the new year). */
    public static function inSeason(array $season, CarbonInterface $now): bool
    {
        $day = $now->format('m-d');

        return $season['from'] <= $season['to']
            ? $day >= $season['from'] && $day <= $season['to']
            : $day >= $season['from'] || $day <= $season['to'];
    }
}
