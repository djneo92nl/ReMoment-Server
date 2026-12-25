<?php

namespace App\Livewire;

use App\Domain\Catalogue\SuggestedArtists;
use App\Domain\Library\DailyMix;
use App\Domain\Library\Discover;
use App\Domain\Library\DiscoverFilter;
use App\Domain\Library\LeadingSource;
use App\Domain\Library\LibraryPlayback;
use App\Models\Media\Album;
use App\Models\Media\SuggestedArtist;
use App\Models\Media\Track;
use App\Support\SelectedDevice;
use Livewire\Component;

/**
 * The Discover hub (`/library/discover`, docs/frontend/discover.md): every shelf of `Domain\Library\Discover` on one page, the
 * same data as `GET /api/library/discover`. Rendered by the section's `kind`, so a new section needs no change here. Track
 * rows play on the player pinned in this browser; the random picks have their own seed, so "Another pick" rolls again without
 * touching the other shelves.
 */
class DiscoverHub extends Component
{
    public string $scope = 'local';

    /** Seed of the random picks. */
    public int $seed = 0;

    public ?string $notice = null;

    public function mount(string $scope = 'local'): void
    {
        $this->scope = $scope;
        $this->seed = random_int(1, 1_000_000);
    }

    public function anotherPick(): void
    {
        $this->seed = random_int(1, 1_000_000);
    }

    /** Takes an album off the Discover shelves (it can be shown again on its album page). */
    public function hideAlbum(int $albumId): void
    {
        if ($album = Album::find($albumId)) {
            DiscoverFilter::setHidden($album, true);
            $this->notice = '"'.$album->name.'" is hidden from Discover. Show it again on its album page.';
        }
    }

    /** "Not interested": takes a suggested artist off the shelf for good. */
    public function dismissArtist(int $id): void
    {
        if ($artist = SuggestedArtist::find($id)) {
            SuggestedArtists::dismiss($artist);
        }
    }

    /** Plays a library track on the player pinned in this browser. */
    public function playTrack(int $trackId): void
    {
        $this->notice = null;
        $device = app(SelectedDevice::class)->device();
        $track = Track::find($trackId);

        if ($device === null) {
            $this->notice = 'Pick a player in the bar below first.';

            return;
        }
        if ($track === null) {
            return;
        }

        try {
            app(LibraryPlayback::class)->playTrack($device, $track);
        } catch (\Throwable $e) {
            $this->notice = $e->getMessage();
        }
    }

    /** Plays today's daily mix on the player pinned in this browser (what the player can play, in turns). */
    public function playDailyMix(): void
    {
        $this->notice = null;
        $device = app(SelectedDevice::class)->device();

        if ($device === null) {
            $this->notice = 'Pick a player in the bar below first.';

            return;
        }

        $tracks = DailyMix::tracks(DailyMix::picks(LeadingSource::hidden($this->scope), null, $device));
        if ($tracks->isEmpty()) {
            $this->notice = 'Nothing in today\'s mix can be played on this player.';

            return;
        }

        try {
            app(LibraryPlayback::class)->playTracks($device, $tracks);
        } catch (\Throwable $e) {
            $this->notice = $e->getMessage();
        }
    }

    public function render()
    {
        return view('livewire.discover-hub', [
            'sections' => Discover::sections(LeadingSource::hidden($this->scope), seed: $this->seed),
        ]);
    }
}
