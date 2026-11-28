<?php

namespace App\Domain\DlnaServer;

use App\Domain\Artwork\LibraryItemArtwork;
use App\Domain\Storage\StreamUrl;
use App\Models\File;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Genre;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use App\Models\TrackFile;
use Illuminate\Database\Eloquent\Builder;

/**
 * The object tree a DLNA client browses: `0` root, `ar` Artists, `al` Albums, `ge` Genres, `pl` Playlists, `rc` Recently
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

    private const ROOT = [
        'ar' => 'Artists', 'al' => 'Albums', 'ge' => 'Genres', 'pl' => 'Playlists', 'rc' => 'Recently added',
    ];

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
            'ge' => ($g = Genre::find($key)) ? $this->container($id, 'ge', $g->name, $this->localTracks()->whereHas('genreRelation', fn ($q) => $q->where('genres.id', $g->id))->count()) : null,
            'pl' => ($p = Playlist::find($key)) ? $this->playlistObject($p) : null,
            'tr' => ($t = $this->localTracks()->with('album', 'artist')->find($key)) ? $this->trackObject($t, $t->album_id ? 'al:'.$t->album_id : 'al') : null,
            default => null,
        };
    }

    /**
     * @return array{objects: list<array<string, mixed>>, total: int}|null null when the id is not a container
     */
    public function children(string $id, int $start = 0, int $count = 0): ?array
    {
        $start = max(0, $start);
        $count = $count <= 0 ? self::MAX_PAGE : min($count, self::MAX_PAGE);

        if ($id === '0') {
            $objects = array_map(fn ($key, $title) => $this->container($key, '0', $title, $this->count($key)), array_keys(self::ROOT), self::ROOT);

            return ['objects' => array_slice($objects, $start, $count), 'total' => count($objects)];
        }

        [$kind, $key] = $this->split($id);

        return match (true) {
            $id === 'ar' => $this->page($this->artists(), $start, $count, fn (Artist $a) => $this->artistObject($a)),
            $id === 'al' => $this->page($this->albums()->with('artist'), $start, $count, fn (Album $a) => $this->albumObject($a, 'al')),
            $id === 'ge' => $this->page(Genre::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->orderBy('name'), $start, $count,
                fn (Genre $g) => $this->container('ge:'.$g->id, 'ge', $g->name, $this->localTracks()->whereHas('genreRelation', fn ($q) => $q->where('genres.id', $g->id))->count())),
            $id === 'pl' => $this->page(Playlist::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->orderBy('name'), $start, $count, fn (Playlist $p) => $this->playlistObject($p)),
            $id === 'rc' => $this->recentlyAdded($start, $count),
            $kind === 'ar' => $this->artistChildren($key, $start, $count),
            $kind === 'al' => $this->albumTracks($key, $start, $count),
            $kind === 'ge' => $this->page($this->localTracks()->with('album', 'artist')->whereHas('genreRelation', fn ($q) => $q->where('genres.id', $key))->orderBy('tracks.name'), $start, $count, fn (Track $t) => $this->trackObject($t, $id)),
            $kind === 'pl' => $this->playlistTracks($key, $start, $count),
            default => null,
        };
    }

    /** Whether the id is a known container (a client that browses an item gets `null` from `children`). */
    public function isContainer(string $id): bool
    {
        return $id === '0' || isset(self::ROOT[$id]) || in_array($this->split($id)[0], ['ar', 'al', 'ge', 'pl'], true);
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

    private function albums(): Builder
    {
        return Album::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->orderBy('name');
    }

    private function count(string $root): int
    {
        return match ($root) {
            'ar' => $this->artists()->count(),
            'al' => $this->albums()->count(),
            'ge' => Genre::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->count(),
            'pl' => Playlist::query()->whereHas('tracks', fn ($q) => $this->scopeLocal($q))->count(),
            'rc' => min(100, $this->localTracks()->count()),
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

    /** The newest 100 tracks, newest first. */
    private function recentlyAdded(int $start, int $count): array
    {
        $ids = $this->localTracks()->orderByDesc('tracks.id')->limit(100)->pluck('tracks.id');
        $tracks = Track::with('album', 'artist')->whereIn('id', $ids->slice($start, $count))->orderByDesc('id')->get();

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

        $query = $playlist->tracks()->getQuery()->with('album', 'artist');
        $this->scopeLocal($query);

        return $this->page($query, $start, $count, fn (Track $t) => $this->trackObject($t, 'pl:'.$playlist->id));
    }

    /** @return array<string, mixed> */
    private function container(string $id, string $parent, string $title, int $childCount, array $extra = []): array
    {
        return ['id' => $id, 'parent' => $parent, 'kind' => 'container', 'title' => $title, 'class' => 'object.container', 'child_count' => $childCount] + $extra;
    }

    private function artistObject(Artist $artist): array
    {
        $albums = $this->albums()->where('albums.artist_id', $artist->id)->count();

        return $this->container('ar:'.$artist->id, 'ar', $artist->name, $albums, ['class' => 'object.container.person.musicArtist']);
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

        return $this->container('pl:'.$playlist->id, 'pl', $playlist->name, $count, ['class' => 'object.container.playlistContainer', 'art' => $this->art($playlist->images)]);
    }

    private function trackObject(Track $track, string $parent): array
    {
        $links = $track->trackFiles()->with('file')->get()->filter(fn (TrackFile $l) => $l->role === TrackFile::ORIGINAL && $l->file?->status === File::PRESENT);
        $file = ($links->first(fn (TrackFile $l) => $l->is_primary) ?? $links->first())?->file;

        return [
            'id' => 'tr:'.$track->id, 'parent' => $parent, 'kind' => 'item', 'title' => $track->name, 'class' => 'object.item.audioItem.musicTrack',
            'child_count' => 0, 'artist' => $track->artist?->name, 'album' => $track->album?->name,
            'track_number' => $track->metaInt('track_number'), 'genre' => $track->genres()[0] ?? null,
            'date' => $track->album?->released_at?->format('Y-m-d'), 'art' => $this->art($track->album?->images),
            'duration' => $file?->duration ?? $track->duration,
            'url' => StreamUrl::withExtension($track->id, $file?->extension),
            'mime' => $file?->mime_type ?: 'audio/mpeg', 'size' => $file?->size, 'bitrate' => $file?->bitrate,
            'sample_rate' => $file?->sample_rate, 'channels' => $file?->channels, 'bit_depth' => $file?->bit_depth,
        ];
    }

    /** The cover as a client can fetch it: our processed proxy, never the original URL; null until it is processed. */
    private function art(?array $images): ?string
    {
        $url = $images[0]['url'] ?? null;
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
