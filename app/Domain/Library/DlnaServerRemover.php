<?php

namespace App\Domain\Library;

use App\Domain\Artwork\ArtworkCache;
use App\Domain\Artwork\LibraryArtwork;
use App\Jobs\RemoveDlnaServer;
use App\Models\DlnaServer;
use App\Models\ImportItem;
use App\Models\Media\Album;
use App\Models\Media\Track;
use App\Models\Play;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Deletes a DLNA server with the library that came from it. A track that is also an own file, or on another DLNA server,
 * only loses this source; every other track goes, one with just a Spotify id left included (Spotify is not a library).
 * Plays stay as text plays (LibraryRemover). The server itself is never contacted. Safe to run again after a failure.
 */
final class DlnaServerRemover
{
    /** Queues the removal; false while an import from the server is still running or one is already queued. */
    public static function queue(DlnaServer $server): bool
    {
        if (self::isImporting($server) || !Cache::add(self::key($server->id), true, now()->addDay())) {
            return false;
        }

        RemoveDlnaServer::dispatch($server->id);

        return true;
    }

    public static function isRemoving(DlnaServer $server): bool
    {
        return Cache::has(self::key($server->id));
    }

    public static function release(int $serverId): void
    {
        Cache::forget(self::key($serverId));
    }

    public static function isImporting(DlnaServer $server): bool
    {
        return ImportItem::where('kind', ImportItem::KIND_DLNA)->where('source_id', $server->id)
            ->whereIn('status', [ImportItem::QUEUED, ImportItem::RUNNING])->exists();
    }

    /** @return array{removed: int, kept: int} tracks that go, and tracks that stay because another library has them */
    public static function counts(DlnaServer $server): array
    {
        $all = self::tracksOf($server)->count();
        $kept = self::elsewhere(self::tracksOf($server), $server)->count();

        return ['removed' => $all - $kept, 'kept' => $kept];
    }

    /** @return array{removed: int, kept: int} */
    public function remove(DlnaServer $server): array
    {
        $kept = self::elsewhere(self::tracksOf($server), $server)->pluck('tracks.id');

        foreach ($kept->chunk(200) as $ids) {
            foreach (Track::whereIn('id', $ids)->get() as $track) {
                $this->unlink($track, $server);
            }
        }

        $removed = 0;
        // Never one that another library has, whatever id it still carries.
        self::tracksOf($server)->whereNot(fn (Builder $q) => self::elsewhere($q, $server))->chunkById(200, function ($tracks) use (&$removed) {
            foreach ($tracks as $track) {
                $removed += LibraryRemover::track($track, force: true) ? 1 : 0;
            }
        });

        $this->forgetCovers($server);
        $server->delete();

        return ['removed' => $removed, 'kept' => $kept->count()];
    }

    private static function tracksOf(DlnaServer $server): Builder
    {
        return Track::query()->where(fn (Builder $q) => $q
            ->whereHas('metadata', fn ($m) => $m->where('key', 'dlna_url')->where('source', self::source($server)))
            ->orWhere(fn (Builder $own) => $own->where('tracks.source', 'dlna')->where('tracks.external_id', 'like', $server->id.':%')));
    }

    /** Those of the tracks that an own file or another DLNA server also has. */
    private static function elsewhere(Builder $tracks, DlnaServer $server): Builder
    {
        return $tracks->where(fn (Builder $q) => $q
            ->whereRaw("coalesce(tracks.source, '') = 'files'")   // null-safe: remove() negates this
            ->orWhereHas('trackFiles')
            ->orWhereHas('metadata', fn ($m) => $m->where('key', 'dlna_url')->where('source', '!=', self::source($server))));
    }

    private function unlink(Track $track, DlnaServer $server): void
    {
        $track->metadata()->where('source', self::source($server))->delete();
        // The object id of a merged record is kept as a row of source `dlna`: "{server}:{object}".
        $track->metadata()->where('key', 'external_id')->where('source', 'dlna')->where('value', 'like', $server->id.':%')->delete();

        // The other DLNA server, if there is one, keeps the track a `dlna` one; else it is an own file.
        $onDlna = $track->metadata()->where('key', 'dlna_url')->where('source', 'like', 'dlna:%')->exists();
        if ($track->source === 'dlna' && !$onDlna) {
            $track->source = 'files';
        }
        if (str_starts_with((string) $track->external_id, $server->id.':')) {
            $track->external_id = null;
        }
        $track->save();
    }

    /** Covers still addressed on the server would be asked for again and again, and time out once it is gone. */
    private function forgetCovers(DlnaServer $server): void
    {
        $base = "http://{$server->ip}:{$server->port}/";
        $address = '%'.$server->ip.':'.$server->port.'%';

        Album::where('images', 'like', $address)->get()
            ->filter(fn (Album $album) => str_starts_with((string) LibraryArtwork::coverUrl($album->images), $base))
            ->each(fn (Album $album) => $album->update(['images' => null]));

        Play::where('image_url', 'like', $base.'%')->distinct()->pluck('image_url')
            ->reject(fn (string $url) => ArtworkCache::has($url))
            ->each(fn (string $url) => Play::where('image_url', $url)->update(['image_url' => null]));
    }

    private static function source(DlnaServer $server): string
    {
        return 'dlna:'.$server->id;
    }

    private static function key(int $serverId): string
    {
        return "dlna-server-removing:{$serverId}";
    }
}
