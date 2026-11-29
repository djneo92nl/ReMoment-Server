<?php

namespace App\Console\Commands\Library;

use App\Domain\Import\DlnaImporter;
use App\Domain\Profile\Profile;
use App\Models\DlnaServer;
use Illuminate\Console\Command;

class ImportDlnaLibrary extends Command
{
    protected $signature = 'library:import-dlna
        {server? : Id, IP address or name of a known DLNA server (omit when there is only one)}
        {--root= : Folder to start in (title, object id or a path like Muziek/Albums)}
        {--album= : Only tracks whose album name contains this text}
        {--limit= : Import at most this many tracks}
        {--allow-transcodes : Accept tracks the server only offers as its own transcode (the default setting decides otherwise)}
        {--owner= : Put the imported tracks in the library of this profile (its name; without it nobody owns them)}
        {--dry-run : Show the plan (counts, bytes, free space, skips) and stop}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Copy the tracks of a DLNA server into the local library (files, tags, cover); the DLNA source stays linked';

    public function handle(DlnaImporter $importer): int
    {
        if (!Profile::allows('file_storage')) {
            $this->error('Importing needs own file storage, which this profile does not run.');

            return self::FAILURE;
        }

        $server = $this->server();
        if ($server === null) {
            return self::FAILURE;
        }

        $ownerOption = $this->option('owner') ? \App\Models\LibraryOwner::whereRaw('lower(name) = ?', [mb_strtolower((string) $this->option('owner'))])->first() : null;
        if ($this->option('owner') && $ownerOption === null) {
            $this->error('No such profile: '.$this->option('owner'));

            return self::FAILURE;
        }

        $options = array_filter([
            'owner_id' => $ownerOption?->id,
            'root' => $this->option('root') ?: null,
            'album' => $this->option('album') ?: null,
            'limit' => $this->option('limit') ?: null,
            'allow_transcodes' => $this->option('allow-transcodes') ? true : null,
        ], fn ($v) => $v !== null);

        try {
            $this->info("Planning the import from {$server->friendly_name} ({$server->ip}:{$server->port}) ...");
            $plan = $importer->plan($server, $options);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->report($plan);

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        if ($plan['importable'] === 0) {
            $this->warn('Nothing to import.');

            return self::SUCCESS;
        }
        if (!$this->option('yes') && $this->input->isInteractive() && !$this->confirm('Start the import?', true)) {
            return self::SUCCESS;
        }

        try {
            $result = $importer->start($server, $options);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued {$result['queued']} file(s) in batch {$result['batch']} on the 'heavy' queue.");
        $this->line('Follow it with: php artisan tinker --execute="App\Models\ImportItem::where(\'batch\', \''.$result['batch'].'\')->get([\'title\',\'status\',\'reason\'])" or GET /api/admin/import/batches/'.$result['batch']);

        return self::SUCCESS;
    }

    private function server(): ?DlnaServer
    {
        $key = $this->argument('server');

        if ($key === null) {
            $all = DlnaServer::orderBy('friendly_name')->get();
            if ($all->count() === 1) {
                return $all->first();
            }
            $this->error($all->isEmpty()
                ? 'No DLNA server is known yet. Run php artisan library:scan first.'
                : 'Several DLNA servers are known, name one: '.$all->map(fn ($s) => "{$s->id} ({$s->friendly_name}, {$s->ip})")->implode('; '));

            return null;
        }

        $server = DlnaServer::where('id', ctype_digit((string) $key) ? $key : 0)->orWhere('ip', $key)->orWhere('friendly_name', $key)->first();
        if ($server === null) {
            $this->error("No known DLNA server '{$key}'.");
        }

        return $server;
    }

    private function report(array $plan): void
    {
        $this->line(sprintf('  %d track(s) found, %d to import (%s)', $plan['total'], $plan['importable'], $this->size($plan['bytes'])));
        $this->line('  free on the library: '.($plan['free_bytes'] === null ? 'unknown' : $this->size($plan['free_bytes'])).' (keeping '.$this->size($plan['min_free_bytes']).' spare)');
        foreach ($plan['skipped'] as $reason => $count) {
            $this->line("  skipped: {$count} × {$reason}");
        }
        if (!$plan['enough_space']) {
            $this->error('  Not enough free space for this plan.');
        }
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? number_format($bytes / 1024 ** 3, 1).' GB' : number_format($bytes / 1024 ** 2, 0).' MB';
    }
}
