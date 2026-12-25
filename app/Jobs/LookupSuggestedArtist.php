<?php

namespace App\Jobs;

use App\Domain\Catalogue\SuggestedArtists;
use App\Domain\Health\Queues;
use App\Jobs\Concerns\EnrichesFromSource;
use App\Models\Media\SuggestedArtist;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\RateLimited;

/** Finds a suggested artist on Spotify (one search): the page to listen on and a photo. */
class LookupSuggestedArtist implements ShouldBeUnique, ShouldQueue
{
    use EnrichesFromSource;

    public function __construct(public readonly SuggestedArtist $artist)
    {
        $this->onQueue(Queues::CATALOGUE);
    }

    public function uniqueId(): string
    {
        return (string) $this->artist->id;
    }

    public function middleware(): array
    {
        return [new RateLimited('spotify')];
    }

    public function handle(SuggestedArtists $suggestions): void
    {
        $suggestions->lookup($this->artist);
    }
}
