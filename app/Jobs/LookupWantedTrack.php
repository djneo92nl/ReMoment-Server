<?php

namespace App\Jobs;

use App\Domain\Catalogue\WantedTrackSpotify;
use App\Domain\Health\Queues;
use App\Jobs\Concerns\EnrichesFromSource;
use App\Models\Media\WantedTrack;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\RateLimited;

/** Finds a wished song on Spotify (one search), so it can be played from the wishlist. */
class LookupWantedTrack implements ShouldBeUnique, ShouldQueue
{
    use EnrichesFromSource;

    public function __construct(public readonly WantedTrack $song)
    {
        $this->onQueue(Queues::CATALOGUE);
    }

    public function uniqueId(): string
    {
        return (string) $this->song->id;
    }

    public function middleware(): array
    {
        return [new RateLimited('spotify')];
    }

    public function handle(WantedTrackSpotify $spotify): void
    {
        $spotify->lookup($this->song);
    }
}
