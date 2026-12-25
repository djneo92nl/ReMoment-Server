<?php

namespace App\Jobs;

use App\Domain\Health\Queues;
use App\Domain\Library\ListenCounts;
use App\Jobs\Concerns\EnrichesFromSource;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\RateLimited;

/** Listener counts and tags of everything that is due, in bulk (ListenCounts); queued by the daily `library:enrich`. A retry goes on where it stopped. */
class FetchListenCounts implements ShouldBeUnique, ShouldQueue
{
    use EnrichesFromSource;

    public int $timeout = 3500;

    public function __construct()
    {
        $this->onQueue(Queues::CATALOGUE);
    }

    public function middleware(): array
    {
        return [new RateLimited('listenbrainz')];
    }

    public function handle(ListenCounts $counts): void
    {
        $counts->refresh();
    }
}
