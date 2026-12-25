<?php

namespace App\Listeners\Device;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Events\Device\DeviceStateChanged;
use App\Services\MqttService;

class PublishStateToMqtt
{
    public function __construct(
        protected MqttService $mqttService
    ) {}

    public function handle(DeviceStateChanged $event): void
    {
        $state = $this->current($event);

        // Another process can change the state while this one publishes, and its message may reach the broker first.
        // Look again afterwards, so the last message is always the state the API reports.
        do {
            $published = $state;

            // Retained, so a subscriber that connects later immediately gets the current state.
            $this->mqttService->publish(
                "remoment/player/{$event->deviceId}/state",
                json_encode(['state' => $published->value]),
                retain: true,
            );

            $state = $this->current($event);
        } while ($state !== $published);
    }

    /** The cached state (what the API answers), or the event's own when nothing is cached. */
    private function current(DeviceStateChanged $event): State
    {
        return DeviceCache::hasState($event->deviceId) ? DeviceCache::getState($event->deviceId) : $event->state;
    }
}
