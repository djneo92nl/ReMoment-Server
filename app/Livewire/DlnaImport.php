<?php

namespace App\Livewire;

use App\Domain\Import\DlnaImporter;
use App\Models\DlnaServer;
use App\Models\ImportItem;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Import to local library" on /settings/dlna: choose a folder or album, see the pre-flight (tracks, size, free
 * space, skips), start, follow the batch. The same code as the REST API (`Domain\Import\DlnaImporter`); the page
 * is behind the admin login.
 */
class DlnaImport extends Component
{
    #[Locked]
    public int $serverId;

    public bool $open = false;

    public string $root = '';

    public string $album = '';

    /** @var array<string, mixed>|null the plan without its items */
    public ?array $plan = null;

    public ?string $error = null;

    #[Locked]
    public ?string $batch = null;

    public function mount(int $serverId): void
    {
        $this->serverId = $serverId;
    }

    public function toggle(): void
    {
        $this->open = !$this->open;
    }

    public function check(DlnaImporter $importer): void
    {
        $this->error = null;
        $this->plan = null;

        try {
            $plan = $importer->plan($this->server(), $this->options());
        } catch (\InvalidArgumentException $e) {
            $this->error = $e->getMessage();

            return;
        }

        unset($plan['items'], $plan['skipped_items']);
        $plan['skips'] = array_slice($plan['skips'], 0, 25);
        $this->plan = $plan;
    }

    public function start(DlnaImporter $importer): void
    {
        $this->error = null;

        try {
            $this->batch = $importer->start($this->server(), $this->options())['batch'];
            $this->plan = null;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function another(): void
    {
        $this->batch = null;
        $this->plan = null;
    }

    public function cancel(): void
    {
        if ($this->batch !== null) {
            ImportItem::where('batch', $this->batch)->where('status', ImportItem::QUEUED)
                ->update(['status' => ImportItem::CANCELLED, 'reason' => 'cancelled', 'finished_at' => now()]);
        }
    }

    public function render(): View
    {
        $counts = $this->batch === null ? [] : ImportItem::where('batch', $this->batch)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $failed = $this->batch === null ? collect() : ImportItem::where('batch', $this->batch)->where('status', ImportItem::FAILED)->limit(10)->get(['title', 'reason']);

        return view('livewire.dlna-import', ['counts' => $counts, 'failed' => $failed,
            'working' => ($counts[ImportItem::QUEUED] ?? 0) + ($counts[ImportItem::RUNNING] ?? 0) > 0]);
    }

    private function server(): DlnaServer
    {
        return DlnaServer::findOrFail($this->serverId);
    }

    private function options(): array
    {
        return array_filter(['root' => trim($this->root) ?: null, 'album' => trim($this->album) ?: null], fn ($v) => $v !== null);
    }
}
