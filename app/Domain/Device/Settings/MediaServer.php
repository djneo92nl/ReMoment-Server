<?php

namespace App\Domain\Device\Settings;

/** A DLNA media server a device can take its library from (B&O `BeoDevice/dlnaSettings`). */
final readonly class MediaServer
{
    /**
     * @param  string  $id  the server's uuid without the `uuid:` prefix, safe in a URL
     * @param  string  $status  the device's own: `available`, `harvestFullScanInProgress`, `harvestRescanInProgress`, `harvestDone`, ...
     * @param  bool  $canHarvest  the device offers `harvest` on this server (only the selected one does)
     * @param  bool  $thisServer  it is this ReMoment server (its UDN)
     * @param  string  $path  the last segment of the device's own modify link; not part of the API output
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $ip,
        public bool $selected,
        public string $status,
        public bool $scanning,
        public bool $canHarvest,
        public bool $thisServer,
        public string $path,
    ) {}

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'ip' => $this->ip,
            'selected' => $this->selected,
            'status' => $this->status,
            'scanning' => $this->scanning,
            'can_harvest' => $this->canHarvest,
            'this_server' => $this->thisServer,
        ];
    }
}
