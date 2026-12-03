<?php

namespace App\Integrations\Contracts;

use App\Domain\Device\Settings\MediaServersState;

/**
 * The DLNA server a device builds its own library from (the B&O Moment: its tablet browsing and mood wheel). Only for
 * models that have it (see HardwareFeatures / AseFeatureGate, feature `device_media_server`).
 */
interface DeviceMediaServerInterface
{
    public function getMediaServers(): MediaServersState;

    /**
     * Makes this the server the device uses (the device deselects the others and scans it).
     *
     * @throws \InvalidArgumentException an unknown server id
     */
    public function selectMediaServer(string $id): void;

    /**
     * Has the device read the server's library again. Only the selected server offers it.
     *
     * @throws \InvalidArgumentException an unknown server id
     * @throws \App\Integrations\Common\UnsupportedOperationException the device offers no harvest on it
     */
    public function harvestMediaServer(string $id): void;
}
