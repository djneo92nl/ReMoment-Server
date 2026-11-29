<?php

namespace App\Console\Commands\Library;

use App\Domain\Import\PeerImporter;
use App\Domain\Profile\Profile;
use App\Models\Peer;
use Illuminate\Console\Command;

class ImportPeerLibrary extends Command
{
    protected $signature = 'library:import-peer {peer? : Peer id (omit when there is only one active peer)}
        {--artist= : Only tracks whose artist contains this text}
        {--album= : Only tracks whose album contains this text}
        {--limit= : Import at most this many tracks}
        {--all : Ignore what an earlier full import already fetched and look at the whole library}
        {--owner= : Put the imported tracks in the library of this profile (its name; without it nobody owns them)}
        {--dry-run : Show the plan (counts, bytes, free space, skips) and stop}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Copy the library of another ReMoment server: the files plus the analysis, embeddings and metadata it already computed';

    public function handle(PeerImporter $importer): int
    {
        if (!Profile::allows('file_storage')) {
            $this->error('Importing needs own file storage, which this profile does not run.');

            return self::FAILURE;
        }

        $peer = $this->peer();
        if ($peer === null) {
            return self::FAILURE;
        }

        $ownerOption = $this->option('owner') ? \App\Models\LibraryOwner::whereRaw('lower(name) = ?', [mb_strtolower((string) $this->option('owner'))])->first() : null;
        if ($this->option('owner') && $ownerOption === null) {
            $this->error('No such profile: '.$this->option('owner'));

            return self::FAILURE;
        }

        $options = array_filter([
            'owner_id' => $ownerOption?->id,
            'artist' => $this->option('artist') ?: null, 'album' => $this->option('album') ?: null,
            'limit' => $this->option('limit') ?: null, 'all' => $this->option('all') ? true : null,
        ], fn ($v) => $v !== null);

        try {
            $this->info("Planning the import from {$peer->name} ...");
            $plan = $importer->plan($peer, $options);
        } catch (\Throwable $e) {
            $this->error('Could not read the other server: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line(sprintf('  %d track(s) there, %d to download (%d MB), %d already here (only filled in)', $plan['total'], $plan['download'], $plan['bytes'] / 1048576, $plan['mapped']));
        foreach ($plan['skipped'] as $reason => $count) {
            $this->line("  skipped: {$count} x {$reason}");
        }
        if (!$plan['enough_space']) {
            $this->error('  Not enough free space for this plan.');
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        if ($plan['download'] + $plan['mapped'] === 0) {
            $this->warn('Nothing to import.');

            return self::SUCCESS;
        }
        if (!$this->option('yes') && $this->input->isInteractive() && !$this->confirm('Start the import?', true)) {
            return self::SUCCESS;
        }

        try {
            $result = $importer->start($peer, $options);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Queued {$result['queued']} file(s) in batch {$result['batch']} on the 'heavy' queue (GET /api/admin/import/batches/{$result['batch']}).");

        return self::SUCCESS;
    }

    private function peer(): ?Peer
    {
        if ($id = $this->argument('peer')) {
            $peer = Peer::find($id);
            $peer ?: $this->error("No peer {$id}.");

            return $peer;
        }

        $active = Peer::where('status', Peer::ACTIVE)->get();
        if ($active->count() === 1) {
            return $active->first();
        }
        $this->error($active->isEmpty() ? 'No active peer. Add one with php artisan peer:add <url>.' : 'Several peers, name one: '.$active->map(fn ($p) => "{$p->id} ({$p->name})")->implode('; '));

        return null;
    }
}
