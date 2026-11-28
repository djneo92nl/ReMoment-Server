<?php

namespace App\Console\Commands\Artwork;

use App\Domain\Artwork\Cover\CoverMappingExchange;
use App\Domain\Artwork\Cover\CoverScenes;
use Illuminate\Console\Command;

class CoverMappingImport extends Command
{
    protected $signature = 'artwork:mapping-import
        {file? : File with the LLM answer (a JSON object, a code fence around it is fine)}
        {--merge : Keep what an earlier import changed and add to it (the default replaces it)}
        {--reset : Forget every imported entry and go back to the shipped table}';

    protected $description = 'Import the answer of an LLM into the scene table of generated playlist covers (validated against a fixed schema, stored as data only)';

    public function handle(): int
    {
        if ($this->option('reset')) {
            CoverScenes::reset();
            $this->info('Back to the shipped scene table.');

            return self::SUCCESS;
        }

        $file = $this->argument('file');
        if (!$file || !is_file($file)) {
            $this->error('Give the file with the answer, or --reset.');

            return self::FAILURE;
        }

        try {
            $result = CoverMappingExchange::import((string) file_get_contents($file), !$this->option('merge'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Imported {$result['moods']} mood(s) and {$result['families']} family entries.");
        foreach ($result['dropped'] as $line) {
            $this->line("  dropped: {$line}");
        }

        return self::SUCCESS;
    }
}
