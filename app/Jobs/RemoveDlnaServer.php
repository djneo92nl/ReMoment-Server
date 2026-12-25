<?php

namespace App\Jobs;

use App\Domain\Health\Queues;
use App\Domain\Library\DlnaServerRemover;
use App\Domain\Profile\Profile;
use App\Models\DlnaServer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Deletes a DLNA server and its library (DlnaServerRemover). On the storage worker: thousands of tracks take minutes. */
class RemoveDlnaServer implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3500;

    public function __construct(public readonly int $serverId)
    {
        $this->onQueue(Profile::runsQueue(RunStorageTask::QUEUE) ? RunStorageTask::QUEUE : Queues::HEAVY);
    }

    public function handle(DlnaServerRemover $remover): void
    {
        if ($server = DlnaServer::find($this->serverId)) {
            $result = $remover->remove($server);
            Log::info("DLNA server {$server->friendly_name} deleted: {$result['removed']} tracks removed, {$result['kept']} kept.");
        }

        DlnaServerRemover::release($this->serverId);
    }

    /** The server stays listed, so deleting it can be tried again. */
    public function failed(?\Throwable $e): void
    {
        DlnaServerRemover::release($this->serverId);
    }
}
