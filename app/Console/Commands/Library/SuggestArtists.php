<?php

namespace App\Console\Commands\Library;

use App\Domain\Catalogue\SuggestedArtists;
use App\Jobs\RefreshSuggestedArtists;
use Illuminate\Console\Command;

class SuggestArtists extends Command
{
    protected $signature = 'catalogue:suggest-artists
        {--dry-run : Only list the played artists the suggestions start from}';

    protected $description = 'Refill "Artists you don\'t have yet": artists similar to what is played (ListenBrainz) that the library lacks';

    public function handle(SuggestedArtists $suggestions): int
    {
        if ($this->option('dry-run')) {
            $this->table(['Artist', 'MusicBrainz id', 'Weight'], array_map(fn (array $s) => [$s['name'], $s['mbid'] ?? 'none, skipped', round($s['weight'], 2)], $suggestions->seeds()));

            return self::SUCCESS;
        }

        RefreshSuggestedArtists::dispatch();
        $this->info('Queued.');

        return self::SUCCESS;
    }
}
