<?php

namespace App\Console\Commands\Library;

use App\Domain\Library\Moods;
use App\Domain\Profile\Profile;
use Illuminate\Console\Command;

class SeedMoods extends Command
{
    protected $signature = 'moods:seed';

    protected $description = 'Create the mood playlists of the catalogue that were never created here (a deleted or edited mood is left alone)';

    public function handle(): int
    {
        if (!Profile::allows('library')) {
            $this->line('This profile has no library: no moods.');

            return self::SUCCESS;
        }

        $this->info('Created '.Moods::seedMissing().' mood playlist(s).');

        return self::SUCCESS;
    }
}
