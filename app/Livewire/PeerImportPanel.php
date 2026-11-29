<?php

namespace App\Livewire;

use App\Domain\Import\PeerImporter;
use App\Models\ImportItem;
use App\Models\LibraryOwner;
use App\Models\Peer;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** "Import" for one peer on /settings/peers: optional filter and profile, check, start, follow. Same code as the REST API. */
class PeerImportPanel extends Component
{
    #[Locked]
    public int $peerId;

    public bool $open = false;

    public string $artist = '';

    public string $album = '';

    public string $owner = '';

    /** @var array<string, mixed>|null */
    public ?array $plan = null;

    public ?string $error = null;

    #[Locked]
    public ?string $batch = null;

    public function mount(int $peerId): void
    {
        $this->peerId = $peerId;
    }

    public function toggle(): void
    {
        $this->open = !$this->open;
    }

    public function check(PeerImporter $importer): void
    {
        $this->error = null;
        $this->plan = null;

        try {
            $plan = $importer->plan($this->peer(), $this->options());
        } catch (\Throwable $e) {
            $this->error = 'Could not read the other server: '.$e->getMessage();

            return;
        }

        unset($plan['items'], $plan['skipped_items']);
        $this->plan = $plan;
    }

    public function start(PeerImporter $importer): void
    {
        $this->error = null;

        try {
            $this->batch = $importer->start($this->peer(), $this->options())['batch'];
            $this->plan = null;
        } catch (\Throwable $e) {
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
            ImportItem::where('batch', $this->batch)->where('status', ImportItem::QUEUED)->update(['status' => ImportItem::CANCELLED, 'reason' => 'cancelled', 'finished_at' => now()]);
        }
    }

    public function render(): View
    {
        $counts = $this->batch === null ? [] : ImportItem::where('batch', $this->batch)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();

        return view('livewire.peer-import-panel', [
            'counts' => $counts,
            'working' => ($counts[ImportItem::QUEUED] ?? 0) + ($counts[ImportItem::RUNNING] ?? 0) > 0,
            'owners' => LibraryOwner::where('is_house', false)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function peer(): Peer
    {
        return Peer::findOrFail($this->peerId);
    }

    private function options(): array
    {
        return array_filter([
            'artist' => trim($this->artist) ?: null, 'album' => trim($this->album) ?: null,
            'owner_id' => $this->owner !== '' ? (int) $this->owner : null,
        ], fn ($v) => $v !== null);
    }
}
