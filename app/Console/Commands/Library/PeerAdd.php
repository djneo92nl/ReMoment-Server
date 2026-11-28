<?php

namespace App\Console\Commands\Library;

use App\Domain\Import\PeerService;
use App\Domain\Profile\Profile;
use App\Models\Peer;
use Illuminate\Console\Command;

class PeerAdd extends Command
{
    protected $signature = 'peer:add {url : Address of the other ReMoment server, e.g. http://192.168.1.20:8080}
        {--wait=0 : Seconds to wait for the other admin to approve (polls every 3 seconds)}';

    protected $description = 'Ask another ReMoment server for access to import from it; its admin approves under Settings > Admin & Apps';

    public function handle(PeerService $peers): int
    {
        if (!Profile::allows('file_storage')) {
            $this->error('Importing needs own file storage, which this profile does not run.');

            return self::FAILURE;
        }

        try {
            $peer = $peers->connect($this->argument('url'), (string) config('app.name'));
        } catch (\InvalidArgumentException|\Illuminate\Http\Client\RequestException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($peer->status === Peer::ACTIVE) {
            $this->info("{$peer->name} is already connected (peer {$peer->id}).");

            return self::SUCCESS;
        }

        $this->info("Asked {$peer->name} ({$peer->url}). Its admin must approve this request under Settings > Admin & Apps.");

        $deadline = time() + max(0, (int) $this->option('wait'));
        while ($peer->status === Peer::PENDING && time() < $deadline) {
            sleep(3);
            $peers->refresh($peer);
        }

        $this->line("Status: {$peer->status}".($peer->status === Peer::PENDING ? " (peer {$peer->id}): run php artisan peer:refresh {$peer->id} once it is approved." : " (peer {$peer->id})"));

        return in_array($peer->status, [Peer::ACTIVE, Peer::PENDING], true) ? self::SUCCESS : self::FAILURE;
    }
}
