<?php

namespace App\Domain\Device;

use App\Integrations\BangOlufsen\Ase\AseFeatureGate;
use App\Integrations\Upnp\MusicPlayerDriver as UpnpDriver;
use App\Integrations\Upnp\UpnpCapabilities;
use App\Models\Device;

/**
 * What the hardware of a model can do, which a driver can't tell: every ASE
 * speaker answers the WiSA endpoints, but only the Moment has the radio.
 * (A generic UPnP renderer declares its own at discovery.) Declared per model in config/devices.php (`wisa => true`, `speaker =>
 * 'external'`) and matched on the device's product type.
 */
final class HardwareFeatures
{
    /** Capabilities that need hardware, mapped to the model setting [key, value] that declares it. */
    private const REQUIRES = [
        'wireless_speakers' => ['wisa', true],
        'wired_speakers' => ['speaker', 'external'],
        // The form [key, value, 'contains'] is a list membership, and applies to ASE devices only (AseFeatureGate): the
        // same capability on Sonos, Spotify or UPnP is the driver's own business. docs/architecture/ase-moment-features.md.
        'queue_jump' => ['ase_features', 'queue_jump', 'contains'],
        'seek' => ['ase_features', 'seek', 'contains'],
        'shuffle' => ['ase_features', 'shuffle', 'contains'],
        'repeat' => ['ase_features', 'repeat', 'contains'],
        'vote' => ['ase_features', 'vote', 'contains'],
        'device_content' => ['ase_features', 'device_content', 'contains'],
        'streaming_accounts' => ['ase_features', 'streaming_accounts', 'contains'],
        'device_media_server' => ['ase_features', 'device_media_server', 'contains'],
        'default_volume' => ['ase_features', 'default_volume', 'contains'],
        'regional_settings' => ['ase_features', 'regional_settings', 'contains'],
        'power_timeouts' => ['ase_features', 'power_timeouts', 'contains'],
        'line_in_sensitivity' => ['ase_features', 'line_in_sensitivity', 'contains'],
    ];

    /** False only for a hardware-bound capability the device's model doesn't have. */
    public static function allows(Device $device, string $capability): bool
    {
        // A generic UPnP renderer has what its SCPDs listed (seek, volume), see UpnpCapabilities.
        if (in_array($capability, UpnpCapabilities::OPTIONAL, true) && is_a($device->device_driver, UpnpDriver::class, true)) {
            return UpnpCapabilities::has($device, $capability);
        }

        $requires = self::REQUIRES[$capability] ?? null;

        if ($requires === null) {
            return true;
        }

        if (($requires[2] ?? null) === 'contains') {
            return !AseFeatureGate::isAse($device) || AseFeatureGate::enabled($device, $requires[1]);
        }

        return self::has($device, $requires[0], $requires[1]);
    }

    private static function has(Device $device, string $key, mixed $value): bool
    {
        return (DeviceModels::findByProduct($device->device_product_type)[$key] ?? null) === $value;
    }
}
