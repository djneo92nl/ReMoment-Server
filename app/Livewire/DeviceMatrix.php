<?php

namespace App\Livewire;

use App\Domain\Device\Capabilities;
use App\Domain\Device\DeviceCapabilities;
use App\Domain\Device\DeviceList;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** `/devices/matrix`: devices by capabilities in one grid; "only differences" hides the columns every device agrees on. */
class DeviceMatrix extends Component
{
    public bool $onlyDifferences = false;

    public function render(): View
    {
        $devices = DeviceList::visible()->sortBy(fn ($d) => mb_strtolower($d->device_name))->values();
        $have = $devices->mapWithKeys(fn ($d) => [$d->id => DeviceCapabilities::for($d)]);

        $columns = Capabilities::sort(array_values(array_unique($have->flatten()->all())));

        if ($this->onlyDifferences && $devices->count() > 1) {
            $columns = array_values(array_filter($columns, fn ($c) => $have->filter(fn ($caps) => in_array($c, $caps, true))->count() !== $devices->count()));
        }

        return view('livewire.device-matrix', ['devices' => $devices, 'have' => $have, 'columns' => $columns]);
    }
}
