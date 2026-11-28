<?php

namespace App\Console\Commands\Artwork;

use App\Domain\Artwork\Cover\CoverMappingExchange;
use Illuminate\Console\Command;

class CoverMappingExport extends Command
{
    protected $signature = 'artwork:mapping-export
        {--out= : Write the text to this file instead of printing it}
        {--with-artists : Also list the most common artist names (off by default: only mood and genre names leave the server)}';

    protected $description = 'Write the text to paste into an LLM so it can extend the scene table of generated playlist covers (vocabulary only, no track titles, no history)';

    public function handle(): int
    {
        $text = CoverMappingExchange::export((bool) $this->option('with-artists'));

        if ($out = $this->option('out')) {
            file_put_contents($out, $text);
            $this->info("Written to {$out}: paste it into the LLM of your choice, then run php artisan artwork:mapping-import <file with its answer>.");

            return self::SUCCESS;
        }

        $this->line($text);

        return self::SUCCESS;
    }
}
