<?php

namespace App\Jobs;

use App\Domain\Library\Enrichment;
use App\Jobs\Concerns\EnrichesFromSource;
use App\Models\Media\Artist;
use App\Services\ListenBrainz\ListenBrainzClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Middleware\RateLimited;

/** An artist's similar artists (ListenBrainz: played together by the same people). Listener counts come in bulk: FetchListenCounts. */
class EnrichArtistListenBrainz implements ShouldBeUnique, ShouldQueue
{
    use EnrichesFromSource;

    /** Names kept per artist, closest first. */
    private const KEEP = 60;

    public function __construct(public readonly Artist $artist) {}

    public function uniqueId(): string
    {
        return (string) $this->artist->id;
    }

    public function middleware(): array
    {
        return [new RateLimited('listenbrainz')];
    }

    public function handle(ListenBrainzClient $listenbrainz): void
    {
        $artist = $this->artist;
        $mbid = strtolower((string) Enrichment::mbid($artist));

        if ($mbid === '' || Enrichment::isDone($artist, Enrichment::LISTENBRAINZ)) {
            return;
        }

        if (ListenBrainzClient::isMbid($mbid)) {
            $similar = $listenbrainz->similarArtists($mbid);
            if ($similar === null) {
                // A refusal is not "nothing found": throw, so the job is retried and the artist is not marked done.
                throw new \RuntimeException('ListenBrainz refused the request for similar artists.');
            }
            if ($similar !== []) {
                Enrichment::save($artist, 'similar_artists', json_encode(array_column(array_slice($similar, 0, self::KEEP), 'name'), JSON_UNESCAPED_UNICODE), 'json', Enrichment::LISTENBRAINZ);
            }
        }

        Enrichment::markDone($artist, Enrichment::LISTENBRAINZ);
    }
}
