<?php

namespace App\Console\Commands\Library;

use App\Domain\Import\PeerService;
use App\Models\Peer;
use Illuminate\Console\Command;

class PeerRefresh extends Command
{
    protected $signature = 'peer:refresh {peer? : Peer id; omit for every peer that is waiting}';

    protected $description = 'Check whether another ReMoment server approved the request; an approval stores its token';

    public function handle(PeerService $peers): int
    {
        $list = $this->argument('peer') ? Peer::whereKey($this->argument('peer'))->get() : Peer::where('status', Peer::PENDING)->get();
        if ($list->isEmpty()) {
            $this->warn('No such peer, or nothing is waiting.');

            return self::SUCCESS;
        }

        foreach ($list as $peer) {
            try {
                $this->line("{$peer->id} {$peer->name}: ".$peers->refresh($peer));
            } catch (\Throwable $e) {
                $this->error("{$peer->id} {$peer->name}: ".$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
