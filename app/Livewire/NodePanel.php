<?php

namespace App\Livewire;

use App\Domain\CdPlayer\CdPlayers;
use App\Domain\Device\DeviceCapabilities;
use App\Domain\LineIn\LineIns;
use App\Domain\Players\PlayerClients;
use App\Domain\Profile\Profile;
use App\Domain\Ripper\RipException;
use App\Domain\Ripper\Rips;
use App\Models\Client;
use App\Models\Device;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The node panel of a device page (`/devices/{id}`): when the device is the player of a ReMoment Node (the client that
 * made it, see docs/architecture/unified-client-model.md) the page shows that node: its state, the CD ripper
 * (check the disc, choose the release, follow the rip: the same card as the collection page, for this node only) and
 * its sources (line-in and the CD player: play them on another device, stop them). Nothing for a device that is no node's player.
 * Starting and stopping need the admin login; the line-in play button uses the open REST API like the device cards.
 */
class NodePanel extends Component
{
    public int $deviceId;

    public ?string $error = null;

    public function mount(Device $device): void
    {
        $this->deviceId = $device->id;
    }

    public function stopLineIn(): void
    {
        abort_unless(auth()->check(), 403);
        $this->error = null;

        $node = $this->node();
        if ($node === null || !in_array('line-in', $node->activeRoles(), true)) {
            $this->error = 'This node has no line-in switched on.';

            return;
        }

        LineIns::stop($node);
    }

    /** Reads the disc in the node's drive (the `ripper.status` job) so the track list is known. */
    public function checkDisc(): void
    {
        abort_unless(auth()->check(), 403);
        $this->error = null;

        $node = $this->node();
        if ($node === null || !CdPlayers::find($node->id)) {
            $this->error = 'This node cannot play a CD.';

            return;
        }

        try {
            Rips::start($node);
        } catch (RipException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function stopCd(): void
    {
        abort_unless(auth()->check(), 403);
        $this->error = null;

        $node = $this->node();
        if ($node === null || !CdPlayers::find($node->id)) {
            $this->error = 'This node cannot play a CD.';

            return;
        }

        CdPlayers::stop($node);
    }

    private function node(): ?Client
    {
        $device = Device::find($this->deviceId);

        return $device ? PlayerClients::clientFor($device) : null;
    }

    public function render(): View
    {
        $device = Device::findOrFail($this->deviceId);
        $node = PlayerClients::clientFor($device);

        if ($node === null || $node->status !== 'approved') {
            return view('livewire.node-panel', ['node' => null]);
        }

        $roles = collect($node->roles ?? [])->mapWithKeys(fn (string $role) => [$role => in_array($role, $node->activeRoles(), true)]);
        $lineIn = $roles->get('line-in') ? LineIns::describe($node) : null;
        $cd = CdPlayers::find($node->id) ? CdPlayers::describe($node) : null;
        $targets = [];
        $listening = [];

        if ($lineIn !== null || $cd !== null) {
            $targets = Device::where('hidden', false)->where('id', '!=', $device->id)->orderBy('device_name')->get()
                ->filter(fn (Device $d) => in_array('stream_url', DeviceCapabilities::for($d), true))
                ->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->device_name])->values()->all();
        }
        if ($lineIn !== null) {
            $listening = Device::whereIn('id', $lineIn['device_ids'])->pluck('device_name', 'id')->all();
        }
        $cdListening = $cd === null ? [] : Device::whereIn('id', $cd['device_ids'])->pluck('device_name', 'id')->all();

        return view('livewire.node-panel', [
            'node' => $node,
            'online' => LineIns::online($node),
            'roles' => $roles,
            'status' => $node->node_status ?? [],
            'ripper' => $roles->get('ripper') && Profile::allows('rip_upload'),
            'lineIn' => $lineIn,
            'cd' => $cd,
            'targets' => $targets,
            'listening' => $listening,
            'cdListening' => $cdListening,
        ]);
    }
}
