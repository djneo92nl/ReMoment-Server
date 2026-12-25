<?php

namespace App\Domain\Catalogue;

use App\Domain\Library\Normalizer;
use App\Domain\Library\SpotifyUri;
use App\Jobs\LookupWantedTrack;
use App\Models\Media\WantedTrack;
use App\Services\SpotifyTokenService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * The Spotify id of a wished song (docs/architecture/streaming-discovery.md). A song wished on a Spotify page brings its own; any
 * other is searched once, and stored only when artist and title are both the same after normalizing. Not found is asked again
 * after RETRY_DAYS.
 */
final class WantedTrackSpotify
{
    public const RETRY_DAYS = 30;

    public function __construct(private readonly SpotifyTokenService $spotify) {}

    /** Open wishes without an id that were never looked up, or too long ago. */
    public static function due(): Builder
    {
        return WantedTrack::query()->whereNull('fulfilled_at')->whereNull('spotify_uri')
            ->where(fn (Builder $q) => $q->whereNull('spotify_checked_at')->orWhere('spotify_checked_at', '<', now()->subDays(self::RETRY_DAYS)));
    }

    /** Queues the lookup of one song when it needs one; never an error for the caller. */
    public static function queueFor(WantedTrack $song): void
    {
        try {
            if (app(SpotifyTokenService::class)->isConnected() && self::due()->whereKey($song->id)->exists()) {
                LookupWantedTrack::dispatch($song);
            }
        } catch (\Throwable $e) {
            Log::warning("Spotify lookup of wished song {$song->id} was not queued: {$e->getMessage()}");
        }
    }

    public function lookup(WantedTrack $song): void
    {
        if ($song->spotify_uri !== null || !$this->spotify->isConnected()) {
            return;
        }

        $clean = fn (string $value) => str_replace('"', '', $value);
        $hits = $this->spotify->makeApiClient()
            ->search('track:"'.$clean($song->title).'" artist:"'.$clean($song->artist).'"', 'track', ['limit' => 10])['tracks']['items'] ?? [];

        foreach ($hits as $hit) {
            $artists = array_map(fn ($a) => Normalizer::artist($a['name'] ?? null), $hit['artists'] ?? []);
            if (!empty($hit['id']) && Normalizer::track($hit['name'] ?? null) === $song->title_key && in_array($song->artist_key, $artists, true)) {
                $song->spotify_uri = SpotifyUri::track((string) $hit['id']);
                break;
            }
        }

        $song->spotify_checked_at = now();
        $song->save();
    }
}
