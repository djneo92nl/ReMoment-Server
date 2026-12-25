<?php

namespace App\Jobs;

use App\Domain\Catalogue\SuggestedArtists;
use App\Domain\Health\Queues;
use App\Jobs\Concerns\EnrichesFromSource;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\RateLimited;

/** The nightly refill of "Artists you don't have yet": one ListenBrainz request per played artist whose list is not known yet, one after another. */
class RefreshSuggestedArtists implements ShouldBeUnique, ShouldQueue
{
    use EnrichesFromSource;

    public function __construct()
    {
        $this->onQueue(Queues::CATALOGUE);
    }

    public function uniqueId(): string
    {
        return 'suggested-artists';
    }

    public function middleware(): array
    {
        return [new RateLimited('listenbrainz')];
    }

    public function handle(SuggestedArtists $suggestions): void
    {
        $suggestions->refresh();
    }
}
