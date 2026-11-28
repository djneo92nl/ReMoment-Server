<?php

namespace App\Domain\Owner;

use App\Domain\Storage\LibraryFiles;
use App\Models\File;
use App\Models\LibraryOwner;
use App\Models\Media\Track;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who has a track in their library (docs/architecture/multi-user.md, phase 2). Ownership is a link on the track, not on the
 * file: the same recording in another encoding is another file but the same track, so "I own this track" holds for both, and a
 * duplicate upload (same sha256) only adds a link instead of a second copy. Nothing here changes what anyone sees yet: the
 * library is still shared (phase 4 filters it); this records who owns what.
 */
class Ownerships
{
    /** @return bool true when the link is new */
    public function add(LibraryOwner $owner, Track $track): bool
    {
        return DB::table('library_ownerships')->insertOrIgnore(['library_owner_id' => $owner->id, 'track_id' => $track->id, 'created_at' => now()]) > 0;
    }

    /**
     * "Remove from my library": drops the link only. The track and its files go when no owner is left and nothing else plays
     * it (the existing `deleteTrack` rule); a track nobody ever owned (from before owners existed) is never deleted by this.
     *
     * @return array{removed: bool, deleted: bool}
     */
    public function remove(LibraryOwner $owner, Track $track): array
    {
        $removed = DB::table('library_ownerships')->where('library_owner_id', $owner->id)->where('track_id', $track->id)->delete() > 0;
        if (!$removed || DB::table('library_ownerships')->where('track_id', $track->id)->exists()) {
            return ['removed' => $removed, 'deleted' => false];
        }

        app(LibraryFiles::class)->deleteTrack($track);

        return ['removed' => true, 'deleted' => true];
    }

    /** @return Collection<int, LibraryOwner> */
    public function ownersOf(Track $track): Collection
    {
        return LibraryOwner::whereIn('id', DB::table('library_ownerships')->where('track_id', $track->id)->select('library_owner_id'))->orderBy('name')->get();
    }

    /** @return Builder<Track> the tracks in an owner's library */
    public function tracksOf(LibraryOwner $owner): Builder
    {
        return Track::query()->whereIn('tracks.id', DB::table('library_ownerships')->where('library_owner_id', $owner->id)->select('track_id'));
    }

    /**
     * Puts the tracks of a file (the upload, the import, the scan) in an owner's library; null owner is the House owner.
     *
     * @return int tracks newly added to the library
     */
    public function claimFile(File $file, ?LibraryOwner $owner): int
    {
        $owner ??= app(Owners::class)->house();
        $added = 0;
        foreach ($file->tracks()->pluck('tracks.id') as $trackId) {
            $added += DB::table('library_ownerships')->insertOrIgnore(['library_owner_id' => $owner->id, 'track_id' => $trackId, 'created_at' => now()]);
        }

        return $added;
    }

    /**
     * Gives an owner every local track nobody owns yet: the first profile inheriting the existing library (the migration of
     * decision 2026-11-28). Tracks that already have an owner are left alone. Reversible with `release()`.
     *
     * @return int tracks adopted
     */
    public function adoptUnowned(LibraryOwner $owner): int
    {
        $adopted = 0;
        Track::query()->whereExists(fn ($q) => $q->selectRaw('1')->from('track_files')->join('files', 'files.id', '=', 'track_files.file_id')
            ->whereColumn('track_files.track_id', 'tracks.id')->where('files.status', File::PRESENT))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('library_ownerships')->whereColumn('library_ownerships.track_id', 'tracks.id'))
            ->select('tracks.id')->chunkById(500, function ($tracks) use ($owner, &$adopted) {
                $rows = $tracks->map(fn ($t) => ['library_owner_id' => $owner->id, 'track_id' => $t->id, 'created_at' => now()])->all();
                $adopted += DB::table('library_ownerships')->insertOrIgnore($rows);
            }, 'tracks.id', 'id');

        return $adopted;
    }

    /** Takes every track out of an owner's library (links only; used by `owners:adopt --undo` and when a profile is deleted). */
    public function release(LibraryOwner $owner): int
    {
        return DB::table('library_ownerships')->where('library_owner_id', $owner->id)->delete();
    }

    /** A deleted owner's tracks go to House (decided 2026-11-28); a track House already owns just loses the duplicate link. @return int tracks handed over */
    public function handOverToHouse(LibraryOwner $owner): int
    {
        $house = app(Owners::class)->house();
        $count = 0;
        foreach (DB::table('library_ownerships')->where('library_owner_id', $owner->id)->pluck('track_id')->chunk(500) as $ids) {
            $count += DB::table('library_ownerships')->insertOrIgnore($ids->map(fn ($id) => ['library_owner_id' => $house->id, 'track_id' => $id, 'created_at' => now()])->all());
        }
        $this->release($owner);

        return $count;
    }
}
