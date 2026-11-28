<?php

namespace App\Console\Commands\Library;

use App\Models\Peer;
use Illuminate\Console\Command;

class PeerRemove extends Command
{
    protected $signature = 'peer:remove {peer : Peer id}';

    protected $description = 'Forget another ReMoment server (its token is deleted here; sign it out on that server too under Settings > Admin & Apps)';

    public function handle(): int
    {
        $peer = Peer::find($this->argument('peer'));
        if ($peer === null) {
            $this->error('No such peer.');

            return self::FAILURE;
        }

        $peer->delete();
        $this->info("Removed {$peer->name}. Sign \"Import peer\" out on that server under Settings > Admin & Apps to revoke the token there.");

        return self::SUCCESS;
    }
}
