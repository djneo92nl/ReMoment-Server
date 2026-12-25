<?php

namespace App\Console\Commands\Library;

use App\Domain\Catalogue\WantedTrackSpotify;
use App\Jobs\LookupWantedTrack;
use App\Services\SpotifyTokenService;
use Illuminate\Console\Command;

class LookupWantedTracks extends Command
{
    protected $signature = 'catalogue:wanted-tracks
        {--limit=100 : Maximum number of songs to queue}
        {--dry-run : Only list the songs}';

    protected $description = 'Queue the Spotify lookup of wished songs without a Spotify id, so they can be played from the wishlist';

    public function handle(SpotifyTokenService $spotify): int
    {
        if (!$spotify->isConnected()) {
            $this->warn('Spotify is not connected: nothing to look up.');

            return self::SUCCESS;
        }

        $songs = WantedTrackSpotify::due()->orderByDesc('wanted_at')->limit(max(1, (int) $this->option('limit')))->get();
        foreach ($songs as $song) {
            $this->line(($this->option('dry-run') ? 'would queue ' : 'queued ').$song->artist.' - '.$song->title);
            if (!$this->option('dry-run')) {
                LookupWantedTrack::dispatch($song);
            }
        }

        $this->info($songs->count().' song(s) '.($this->option('dry-run') ? 'due' : 'queued').'.');

        return self::SUCCESS;
    }
}
