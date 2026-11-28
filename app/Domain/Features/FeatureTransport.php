<?php

namespace App\Domain\Features;

use App\Models\Device;

/**
 * Carries a native feature to a device. A transport always talks to the device's own address and uses the driver's own
 * client or the plain protocol: a manifest or a custom feature never holds a secret and cannot name another host.
 */
interface FeatureTransport
{
    /** The current value of a readable feature. */
    public function read(Device $device, FeatureDescriptor $feature): mixed;

    /**
     * Runs a writable feature or an action. Params are validated against the descriptor before this is called.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws \App\Integrations\Common\UnsupportedOperationException when the device cannot do it
     */
    public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed;
}
