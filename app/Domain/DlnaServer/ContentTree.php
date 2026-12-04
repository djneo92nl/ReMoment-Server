<?php

namespace App\Domain\DlnaServer;

use App\Domain\Artwork\LibraryItemArtwork;
use App\Domain\Artwork\PlaylistArtwork;
use App\Domain\Library\Rediscover;
use App\Domain\Storage\Proxies;
use App\Domain\Storage\StreamUrl;
use App\Models\File;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Genre;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use App\Models\TrackFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The object tree a DLNA client browses: `0` root, `ar` Artists, `al` Albums, `tk` Tracks (every local track), `ge` Genres, `pl` Playlists, `rc` Recently
 * added, and below them `ar:{id}`, `al:{id}`, `ge:{id}`, `pl:{id}` and the tracks `tr:{id}`. Ids are strings made from
 * the database id, so they stay stable between browses.
 *
 * Local files only: a track without a present, visible file of our own is never listed (no Spotify, no DLNA relay).
 *
 * Objects are plain arrays: `{id, parent, kind: container|item, title, class, child_count, model}` plus, for an item,
 * the `track` and its `file`; `DidlWriter` turns them into DIDL-Lite.
 */
final class ContentTree
{
    /** One page, whatever the client asks: a client that says "0" (all) still gets a bounded answer, with an honest total. */
    public const MAX_PAGE = 1000;

    /** The class a client recognises a genre folder by (it browsed `ge` once and never went into a genre while ours was plain `object.container`). */
    private const GENRE_CLASS = 'object.container.genre.musicGenre';

    private const ROOT = [
        'ar' => 'Artists', 'al' => 'Albums', 'tk' => 'Tracks', 'ge' => 'Genres', 'pl' => 'Playlists', 'rc' => 'Recently added', 'rd' => 'Rediscover', 'ra' => 'Random albums',
    ];

    /** Albums on a shelf of `ra` (a fresh random pick each time it is browsed) and `rd:{section}`. */
    private const SHELF = 30;

    /** @return array<string, mixed>|null null for an unknown id */
    public function metadata(string $id): ?array
    {
        if ($id === '0') {
            return $this->container('0', '-1', DlnaServerSettings::friendlyName(), count(self::ROOT));
        }

        if (isset(self::ROOT[$id])) {
            return $this->container($id, '0', self::ROOT[$id], $this->count($id));
        }

        [$kind, $key] = $this->split($id);

        return match ($kind) {
            'ar' => ($a = Artist::find($key)) ? $this->artistObject($a) : null,
            'al' => ($a = Album::find($key)) ? $this->albumObject($a, 'al') : null,
            'ge' => ($g = Genre::find($key)) ? $this->container($id, 'ge', $g->name, $this->localTracks()->whereHas('genreRelation', fn ($q) => $q->where('genres.id', $g->id))->count(), ['class' => self::GENRE_CLASS]) : null,
            'pl' => ($p = Playlist::find($key)) ? $this->playlistObject($p) : null,
            'rd' => $this->rediscoverSections()[$key] ?? null ? $this->container($id, 'rd', $this->rediscoverSections()[$key]['title'], count($this->rediscoverAlbumIds($key))) : null,
            'tr' => ($t = $this->localTracks()->with($this->trackWith())->find($key)) ? $this->trackObject($t, $t->album_id ? 'al:'.$t->album_id : 'al') : null,
            default => null,
        };
    }

    /**
     * `$sort` (`SortCriteria`) applies to the Artists, Albums and genre lists; the other containers keep their own order.
     *
     * @return array{objects: list<array<string, mixed>>, total: int}|null null when the id is not a container
     *
     * @throws SearchSyntax a sort property that is not supported
     */
    public function children(string $id, int $start = 0, int $count = 0, string $sort = ''): ?array
    {
        $order = SortCriteria::parse($sort);
        $sorted = function (Builder $query, string $kind) use ($order): Builder {
            if ($order !== []) {
                $this->order($query->reorder(), $kind, $order);
            }

            return $query;
        };
        $start = max(0, $start);
        $count = $count <= 0 ? self::MAX_PAGE : min($count, self::MAX_PAGE);

        if ($id === '0') {
            $objects = array_map(fn ($key, $title) => $this->container($key, '0', $title, $this->count($key)), array_keys(self::ROOT), self::ROOT);

            return ['objects' => array_slice($objects, $start, $count), 'total' => count($objects)];
        }

        [$kind, $key] = $this->split($id);

        return match (true) {
            $id === 'ar' => $this->page($sorted($this->artists(), 'artist'), $start, $count, fn (Artist $a) => $this->artistObject($a)),
            $id === 'al' => $this->page($sorted($this->albums()->with('artist'), 'album'), $start, $count, fn (Album $a) => $this->albumObject($a, 'al')),
            $id === 'tk' => $this->page($sorted($this->localTracks()->with($this->trackWith())->orderBy('tracks.name'), 'track'), $start, $count, fn (Track $t) => $this->trackObject($t, 'tk')),
            $id === 'ge' => $this->page(Genre::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->orderBy('name'), $start, $count,
                fn (Genre $g) => $this->container('ge:'.$g->id, 'ge', $g->name, $this->localTracks()->whereHas('genreRelation', fn ($q) => $q->where('genres.id', $g->id))->count(), ['class' => self::GENRE_CLASS])),
            $id === 'pl' => $this->page($this->playlists(), $start, $count, fn (Playlist $p) => $this->playlistObject($p)),
            $id === 'rc' => $this->recentlyAdded($start, $count),
            $id === 'ra' => $this->randomAlbums($start, $count),
            $id === 'rd' => $this->rediscoverShelves($start, $count),
            $kind === 'rd' => $this->rediscoverAlbums($key, $start, $count),
            $kind === 'ar' => $this->artistChildren($key, $start, $count),
            $kind === 'al' => $this->albumTracks($key, $start, $count),
            $kind === 'ge' => $this->page($sorted($this->localTracks()->with($this->trackWith())->whereHas('genreRelation', fn ($q) => $q->where('genres.id', $key))->orderBy('tracks.name'), 'track'), $start, $count, fn (Track $t) => $this->trackObject($t, $id)),
            $kind === 'pl' => $this->playlistTracks($key, $start, $count),
            default => null,
        };
    }

    /**
     * `Search` below $container (`0` is the whole library, `ar:{id}` and `al:{id}` narrow it): tracks, or albums or artists when the
     * criteria ask for that class. Sorted by `$sort` (`SortCriteria`), else by name.
     *
     * @return array{objects: list<array<string, mixed>>, total: int}|null null when the container is unknown
     *
     * @throws SearchSyntax
     */
    public function search(string $container, string $criteria, string $sort, int $start = 0, int $count = 0): ?array
    {
        $tree = SearchCriteria::parse($criteria);
        $order = SortCriteria::parse($sort);
        $start = max(0, $start);
        $count = $count <= 0 ? self::MAX_PAGE : min($count, self::MAX_PAGE);

        if ($container !== '0' && $this->metadata($container) === null) {
            return null;
        }
        [$scopeKind, $scopeKey] = $this->split($container);

        $class = (string) SearchCriteria::classOf($tree);
        $kind = match (true) {
            str_contains($class, 'musicAlbum') || str_contains($class, 'container.album') => 'album',
            str_contains($class, 'musicArtist') || str_contains($class, 'person') => 'artist',
            str_contains($class, 'playlistContainer') => 'playlist',
            default => 'track',
        };

        $query = match ($kind) {
            'album' => $this->albums()->with('artist')->reorder(),
            'artist' => $this->artists()->reorder(),
            'playlist' => $this->playlists()->reorder(),
            default => $this->localTracks()->with($this->trackWith()),
        };

        if ($kind === 'playlist') {
            // Playlists are one flat list under `pl`; below an artist or album there are none.
            if (in_array($scopeKind, ['ar', 'al'], true)) {
                $query->whereRaw('1 = 0');
            }
        } elseif ($scopeKind === 'ar') {
            $query->where($kind === 'artist' ? 'artists.id' : ($kind === 'album' ? 'albums.artist_id' : 'tracks.artist_id'), $scopeKey);
        } elseif ($scopeKind === 'al') {
            $query->where($kind === 'album' ? 'albums.id' : 'tracks.album_id', $scopeKey);
        }

        $query->where(fn ($q) => $this->constrain($q, $tree, $kind));
        $this->order($query, $kind, $order);

        return $this->page($query, $start, $count, fn (Model $m) => match ($kind) {
            'album' => $this->albumObject($m, 'al'),
            'artist' => $this->artistObject($m),
            'playlist' => $this->playlistObject($m),
            default => $this->trackObject($m, $m->album_id ? 'al:'.$m->album_id : 'al'),
        });
    }

    /** Adds one node of a parsed SearchCriteria to $q. */
    private function constrain(Builder $q, array $node, string $kind): void
    {
        switch ($node[0]) {
            case 'all':
                $q->whereRaw('1 = 1');
                break;
            case 'and':
            case 'or':
                $q->where(function (Builder $w) use ($node, $kind) {
                    $w->where(fn ($x) => $this->constrain($x, $node[1], $kind));
                    $node[0] === 'and'
                        ? $w->where(fn ($x) => $this->constrain($x, $node[2], $kind))
                        : $w->orWhere(fn ($x) => $this->constrain($x, $node[2], $kind));
                });
                break;
            default:
                $this->relation($q, $node[1], $node[2], $node[3], $kind);
        }
    }

    private function relation(Builder $q, string $property, string $op, string $value, string $kind): void
    {
        if ($property === 'upnp:class') {
            $mine = ['track' => 'object.item.audioItem.musicTrack', 'album' => 'object.container.album.musicAlbum', 'artist' => 'object.container.person.musicArtist', 'playlist' => 'object.container.playlistContainer'][$kind];
            $match = match ($op) {
                'derivedfrom' => str_starts_with($mine, $value),
                '=' => $mine === $value,
                '!=' => $mine !== $value,
                default => false,
            };
            $q->whereRaw($match ? '1 = 1' : '1 = 0');

            return;
        }

        $text = fn (Builder $w, string $column) => match ($op) {
            '=' => $w->whereRaw('lower('.$column.') = ?', [mb_strtolower($value)]),
            '!=' => $w->whereRaw('lower('.$column.') != ?', [mb_strtolower($value)]),
            'contains' => $w->where($column, 'like', '%'.$value.'%'),
            'doesNotContain' => $w->where($column, 'not like', '%'.$value.'%'),
            'exists' => strtolower($value) === 'true' ? $w->whereNotNull($column) : $w->whereNull($column),
            default => $w->whereRaw('1 = 0'),
        };

        $applied = match (true) {
            $property === 'dc:title' && $kind === 'track' => $text($q, 'tracks.name'),
            $property === 'dc:title' && $kind === 'playlist' => $text($q, 'playlists.name'),
            ($property === 'dc:title' || $property === 'upnp:album') && $kind === 'album' => $text($q, 'albums.name'),
            in_array($property, ['dc:title', 'upnp:artist', 'dc:creator'], true) && $kind === 'artist' => $text($q, 'artists.name'),
            in_array($property, ['upnp:artist', 'dc:creator'], true) && $kind !== 'artist' => $q->whereHas('artist', fn ($w) => $text($w, 'artists.name')),
            $property === 'upnp:album' && $kind === 'track' => $q->whereHas('album', fn ($w) => $text($w, 'albums.name')),
            $property === 'upnp:genre' && $kind === 'track' => $q->whereHas('genreRelation', fn ($w) => $text($w, 'genres.name')),
            default => null,
        };

        // A property the tree does not know matches nothing, so a client's odd query returns an empty list, not everything.
        if ($applied === null) {
            $q->whereRaw('1 = 0');
        }
    }

    /** @param  list<array{0: string, 1: string}>  $order */
    private function order(Builder $query, string $kind, array $order): void
    {
        $artistName = fn (string $column) => Artist::select('name')->whereColumn('artists.id', $column);
        $albumColumn = fn (string $column) => Album::select($column)->whereColumn('albums.id', 'tracks.album_id');

        $names = ['track' => 'tracks.name', 'album' => 'albums.name', 'artist' => 'artists.name', 'playlist' => 'playlists.name'];
        $ids = ['track' => 'tracks.id', 'album' => 'albums.id', 'artist' => 'artists.id', 'playlist' => 'playlists.id'];

        foreach ($kind === 'playlist' ? array_filter($order, fn ($o) => $o[0] === 'dc:title') : $order as [$property, $direction]) {
            match (true) {
                $property === 'dc:title' => $query->orderBy($names[$kind], $direction),
                $property === 'upnp:artist' => $kind === 'artist' ? $query->orderBy('artists.name', $direction) : $query->orderBy($artistName($kind === 'album' ? 'albums.artist_id' : 'tracks.artist_id'), $direction),
                $property === 'upnp:album' => $kind === 'track' ? $query->orderBy($albumColumn('name'), $direction) : $query->orderBy($kind === 'album' ? 'albums.name' : 'artists.name', $direction),
                $property === 'dc:date' => $kind === 'track' ? $query->orderBy($albumColumn('released_at'), $direction) : $query->orderBy($kind === 'album' ? 'albums.released_at' : 'artists.name', $direction),
                default => null,
            };
        }

        // A stable order for paging.
        $query->orderBy($names[$kind])->orderBy($ids[$kind]);
    }

    /** Whether the id is a known container (a client that browses an item gets `null` from `children`). */
    public function isContainer(string $id): bool
    {
        return $id === '0' || isset(self::ROOT[$id]) || in_array($this->split($id)[0], ['ar', 'al', 'ge', 'pl', 'rd'], true);
    }

    /** @return Builder<Track> */
    public function localTracks(): Builder
    {
        return $this->scopeLocal(Track::query());
    }

    /** Keeps tracks that have a present, visible original file of our own. */
    private function scopeLocal(Builder $query): Builder
    {
        return $query->whereExists(fn ($q) => $q->selectRaw('1')->from('track_files')->join('files', 'files.id', '=', 'track_files.file_id')
            ->whereColumn('track_files.track_id', 'tracks.id')->where('track_files.role', TrackFile::ORIGINAL)
            ->where('files.status', File::PRESENT)->whereNull('files.hidden_at'));
    }

    private function artists(): Builder
    {
        return Artist::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->orderBy('name');
    }

    private function playlists(): Builder
    {
        return Playlist::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->orderBy('name');
    }

    private function albums(): Builder
    {
        return Album::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->orderBy('name');
    }

    private function count(string $root): int
    {
        return match ($root) {
            'ar' => $this->artists()->count(),
            'al' => $this->albums()->count(),
            'tk' => $this->localTracks()->count(),
            'ge' => Genre::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->count(),
            'pl' => $this->playlists()->count(),
            'rc' => min(100, $this->localTracks()->count()),
            'ra' => min(self::SHELF, $this->albums()->count()),
            'rd' => count($this->rediscoverSections()),
            default => 0,
        };
    }

    /** @return array{objects: list<array<string, mixed>>, total: int} */
    private function page(Builder $query, int $start, int $count, \Closure $make): array
    {
        $total = (clone $query)->toBase()->getCountForPagination();
        $models = $query->offset($start)->limit($count)->get();

        return ['objects' => $models->map($make)->values()->all(), 'total' => $total];
    }

    /** @return array<string, array{title: string, description: string, kind: string}> the Rediscover shelves of albums */
    private function rediscoverSections(): array
    {
        return array_filter(Rediscover::sections(), fn (array $s) => $s['kind'] === 'album');
    }

    /** @return list<int> the albums of one Rediscover shelf that have local files, in the shelf's order */
    private function rediscoverAlbumIds(string $key): array
    {
        if (!isset($this->rediscoverSections()[$key])) {
            return [];
        }

        $ids = array_column(Rediscover::select($key, [], self::SHELF), 'id');
        $local = $this->albums()->reorder()->whereIn('albums.id', $ids)->pluck('albums.id')->all();

        return array_values(array_filter($ids, fn ($id) => in_array($id, $local, true)));
    }

    /** The shelves that have something to show (a library with no history has none). */
    private function rediscoverShelves(int $start, int $count): array
    {
        $shelves = [];
        foreach ($this->rediscoverSections() as $key => $section) {
            $n = count($this->rediscoverAlbumIds($key));
            if ($n > 0) {
                $shelves[] = $this->container('rd:'.$key, 'rd', $section['title'], $n);
            }
        }

        return ['objects' => array_slice($shelves, $start, $count), 'total' => count($shelves)];
    }

    private function rediscoverAlbums(string $key, int $start, int $count): ?array
    {
        if (!isset($this->rediscoverSections()[$key])) {
            return null;
        }

        $ids = $this->rediscoverAlbumIds($key);
        $albums = Album::with('artist')->whereIn('id', array_slice($ids, $start, $count))->get()->keyBy('id');

        return ['objects' => array_values(array_filter(array_map(fn ($id) => ($a = $albums->get($id)) ? $this->albumObject($a, 'rd:'.$key) : null, array_slice($ids, $start, $count)))), 'total' => count($ids)];
    }

    /** A random pick of albums, new on every browse. */
    private function randomAlbums(int $start, int $count): array
    {
        $albums = $this->albums()->reorder()->with('artist')->inRandomOrder()->limit(self::SHELF)->get();

        return ['objects' => $albums->slice($start, $count)->map(fn (Album $a) => $this->albumObject($a, 'ra'))->values()->all(), 'total' => $albums->count()];
    }

    /** The newest 100 tracks, newest first. */
    private function recentlyAdded(int $start, int $count): array
    {
        $ids = $this->localTracks()->orderByDesc('tracks.id')->limit(100)->pluck('tracks.id');
        $tracks = Track::with($this->trackWith())->whereIn('id', $ids->slice($start, $count))->orderByDesc('id')->get();

        return ['objects' => $tracks->map(fn (Track $t) => $this->trackObject($t, 'rc'))->values()->all(), 'total' => $ids->count()];
    }

    private function artistChildren(string $key, int $start, int $count): ?array
    {
        if (!Artist::whereKey($key)->exists()) {
            return null;
        }

        return $this->page($this->albums()->where('albums.artist_id', $key)->with('artist'), $start, $count, fn (Album $a) => $this->albumObject($a, 'ar:'.$key));
    }

    private function albumTracks(string $key, int $start, int $count): ?array
    {
        $album = Album::find($key);
        if ($album === null) {
            return null;
        }

        // Disc and track number live in metadata, so the order is made here: an album is small.
        $tracks = $this->localTracks()->with(['album', 'artist', 'metadata' => fn ($q) => $q->whereIn('key', ['disc_number', 'track_number'])])
            ->where('tracks.album_id', $album->id)->get()
            ->sortBy(fn (Track $t) => sprintf('%03d-%04d-%s', $t->metaInt('disc_number') ?? 1, $t->metaInt('track_number') ?? 9999, mb_strtolower($t->name)))->values();

        return ['objects' => $tracks->slice($start, $count)->map(fn (Track $t) => $this->trackObject($t, 'al:'.$album->id))->values()->all(), 'total' => $tracks->count()];
    }

    private function playlistTracks(string $key, int $start, int $count): ?array
    {
        $playlist = Playlist::find($key);
        if ($playlist === null) {
            return null;
        }

        // select tracks.*: the bare builder of the relation selects `*` over the join, so playlist_track.id overwrote the track id
        // (the speaker got /stream/{pivot id}, a 404 it skipped, and no file, so no extension).
        $query = $playlist->tracks()->getQuery()->select('tracks.*')->with($this->trackWith());
        $this->scopeLocal($query);

        return $this->page($query, $start, $count, fn (Track $t) => $this->trackObject($t, 'pl:'.$playlist->id));
    }

    /** @return array<string, mixed> */
    private function container(string $id, string $parent, string $title, int $childCount, array $extra = []): array
    {
        // $extra wins (array_merge, not +): it carries the real class (musicArtist, musicAlbum, playlistContainer).
        return array_merge(['id' => $id, 'parent' => $parent, 'kind' => 'container', 'title' => $title, 'class' => 'object.container', 'child_count' => $childCount], $extra);
    }

    private function artistObject(Artist $artist): array
    {
        $albums = $this->albums()->where('albums.artist_id', $artist->id)->count();

        return $this->container('ar:'.$artist->id, 'ar', $artist->name, $albums, [
            'class' => 'object.container.person.musicArtist', 'art' => $this->proxied($artist->photoUrl()),
        ]);
    }

    private function albumObject(Album $album, string $parent): array
    {
        $count = $this->localTracks()->where('tracks.album_id', $album->id)->count();

        return $this->container('al:'.$album->id, $parent, $album->name, $count, [
            'class' => 'object.container.album.musicAlbum', 'artist' => $album->artist?->name, 'art' => $this->art($album->images),
            'date' => $album->released_at?->format('Y-m-d'),
        ]);
    }

    private function playlistObject(Playlist $playlist): array
    {
        $count = $playlist->tracks()->getQuery()->tap(fn ($q) => $this->scopeLocal($q))->count();

        // The cover the library shows (mosaic of its albums, generated, or its own image), not only the `images` column, which
        // a local playlist rarely has: the Moment's speaker then had no playlist art at all.
        $cover = LibraryItemArtwork::webUrl(PlaylistArtwork::itemFor($playlist)['proxy_320'] ?? null);

        return $this->container('pl:'.$playlist->id, 'pl', $playlist->name, $count, [
            'class' => 'object.container.playlistContainer', 'art' => $cover ? (StreamUrl::storage($cover) ?? $cover) : null,
        ]);
    }

    /** What trackObject() reads, loaded with the page instead of by 3-4 queries per track (a 50-track page took up to 4.5 s). */
    private function trackWith(): array
    {
        return ['album', 'artist', 'genreRelation', 'trackFiles.file', 'metadata' => fn ($q) => $q->where('key', 'track_number')];
    }

    private function trackObject(Track $track, string $parent): array
    {
        $links = ($track->relationLoaded('trackFiles') ? $track->trackFiles : $track->trackFiles()->with('file')->get())->filter(fn (TrackFile $l) => $l->role === TrackFile::ORIGINAL && $l->file?->status === File::PRESENT);
        $file = ($links->first(fn (TrackFile $l) => $l->is_primary) ?? $links->first())?->file;

        return [
            'id' => 'tr:'.$track->id, 'parent' => $parent, 'kind' => 'item', 'title' => $track->name, 'class' => 'object.item.audioItem.musicTrack',
            'child_count' => 0, 'artist' => $track->artist?->name, 'album' => $track->album?->name,
            'track_number' => $track->metaInt('track_number'), 'genre' => $track->genres()[0] ?? null,
            'date' => $track->album?->released_at?->format('Y-m-d'), 'art' => $this->art($track->album?->images),
            'duration' => $file?->duration ?? $track->duration,
            'url' => StreamUrl::withExtension($track->id, $file?->extension),
            'lossy_url' => Proxies::enabled() && Proxies::known('mp3-mid') && !in_array(strtolower((string) $file?->extension), ['mp3', 'm4a', 'aac'], true)
                ? StreamUrl::withProfile('mp3-mid', fn () => StreamUrl::withExtension($track->id, $file?->extension)) : null,
            'mime' => $file?->mime_type ?: 'audio/mpeg', 'size' => $file?->size, 'bitrate' => $file?->bitrate,
            'sample_rate' => $file?->sample_rate, 'channels' => $file?->channels, 'bit_depth' => $file?->bit_depth,
        ];
    }

    /** The cover as a client can fetch it: our processed proxy, never the original URL; null until it is processed. */
    private function art(?array $images): ?string
    {
        return $this->proxied($images[0]['url'] ?? null);
    }

    /** An image URL as a client can fetch it (see art()); null until it is processed. */
    private function proxied(?string $url): ?string
    {
        $proxy = $url ? LibraryItemArtwork::proxy($url, 320) : null;

        return $proxy ? (StreamUrl::storage($proxy) ?? $proxy) : null;
    }

    /** @return array{0: string, 1: string} */
    private function split(string $id): array
    {
        $parts = explode(':', $id, 2);

        return [$parts[0], $parts[1] ?? ''];
    }
}
