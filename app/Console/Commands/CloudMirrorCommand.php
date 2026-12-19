<?php

namespace App\Console\Commands;

use App\Domain\Cloud\CloudAgent;
use App\Domain\Cloud\CloudMirror;
use Illuminate\Console\Command;

class CloudMirrorCommand extends Command
{
    protected $signature = 'cloud:mirror';

    protected $description = 'Copy new music from the cloud-account servers switched on in Settings > ReMoment Cloud';

    public function handle(CloudMirror $mirror, CloudAgent $agent): int
    {
        $online = collect($agent->peers())->pluck('id')->map(fn ($id) => (int) $id);
        foreach (CloudMirror::peers() as $peer) {
            if ($online->contains($peer)) {
                $this->info("Server {$peer}: ".$mirror->run($peer).' queued, '.$mirror->favourites($peer).' favourites marked');
            }
        }

        return self::SUCCESS;
    }
}
