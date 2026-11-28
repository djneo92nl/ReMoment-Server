<?php

namespace App\Listeners\Device;

use App\Domain\Device\DeviceEvents;
use App\Events\Device\DeviceStateChanged;

/** Writes a state transition to the device event log (docs/architecture/devices-pages.md). */
class RecordDeviceEvent
{
    public function handle(DeviceStateChanged $event): void
    {
        DeviceEvents::record($event->deviceId, 'state', ['from' => $event->previous?->value, 'to' => $event->state->value]);
    }
}
