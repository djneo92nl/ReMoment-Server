<?php

namespace App\Livewire;

use App\Domain\Device\DeviceEvents;
use App\Models\Device;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** `/devices/events`: the event log of every device, newest first. Three devices dropping at the same minute is a router, not a device. */
class DeviceEventsFeed extends Component
{
    public string $device = '';

    public array $kinds = [];

    public int $limit = 60;

    public function more(): void
    {
        $this->limit = min($this->limit + 60, 200);
    }

    public function render(): View
    {
        return view('livewire.device-events-feed', [
            'events' => DeviceEvents::recent($this->device !== '' ? (int) $this->device : null, $this->kinds ?: null, null, $this->limit)->load('device:id,device_name'),
            'devices' => Device::orderBy('device_name')->get(['id', 'device_name']),
            'kindOptions' => DeviceEvents::KINDS,
        ]);
    }
}
