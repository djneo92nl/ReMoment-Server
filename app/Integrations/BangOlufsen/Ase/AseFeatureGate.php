<?php

namespace App\Integrations\BangOlufsen\Ase;

use App\Integrations\Common\UnsupportedOperationException;
use App\Models\Device;
use App\Models\DeviceMeta;

/**
 * Which of the tablet-app features (docs/architecture/ase-moment-features.md) an ASE device may use.
 *
 * One ASE driver class serves every B&O model, so a new feature would otherwise show up everywhere. A feature is on for a
 * device when its model lists the key under `ase_features` in config/devices.php (only after it was tried on that model),
 * unless the device carries an override (`device_meta` key `ase_features_override`, set by `php artisan ase:feature`) that
 * says otherwise. Devices of other brands are not gated: {@see \App\Domain\Device\HardwareFeatures} asks only about ASE ones.
 */
final class AseFeatureGate
{
    /** Every key a model list or an override may name. Most are also capability names. Queue jump, seek, shuffle and repeat are not here: all ASE music players have them. */
    public const FEATURES = [
        'vote',
        'device_content', 'streaming_accounts', 'secure_wifi', 'device_media_server',
        'default_volume', 'regional_settings', 'power_timeouts', 'line_in_sensitivity',
        'linked_products', 'association', 'software_update', 'terms_acknowledgement', 'log_reporting',
        'modules_information', 'buffer_setup', 'factory_reset',
    ];

    public const OVERRIDE_KEY = 'ase_features_override';

    /** Whether the device is driven by an ASE driver (music, video or converter). */
    public static function isAse(Device $device): bool
    {
        return is_a((string) $device->device_driver, MusicPlayerDriver::class, true)
            || is_a((string) $device->device_driver, VideoPlayerDriver::class, true)
            || is_a((string) $device->device_driver, ConverterDriver::class, true);
    }

    /** The feature keys the device's model lists. @return list<string> */
    public static function modelFeatures(Device $device): array
    {
        return array_values((array) (\App\Domain\Device\DeviceModels::findByProduct($device->device_product_type)['ase_features'] ?? []));
    }

    /** The device's test overrides, `feature => on|off`. @return array<string, bool> */
    public static function overrides(Device $device): array
    {
        $raw = $device->loadMissing('meta')->meta->firstWhere('key', self::OVERRIDE_KEY)?->value;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? array_map('boolval', array_filter($decoded, fn ($v, $k) => is_string($k) && is_bool($v), ARRAY_FILTER_USE_BOTH)) : [];
    }

    /** The override wins over the model list. A key that is not a known feature is never on. */
    public static function enabled(Device $device, string $feature): bool
    {
        if (!in_array($feature, self::FEATURES, true)) {
            return false;
        }

        return self::overrides($device)[$feature] ?? in_array($feature, self::modelFeatures($device), true);
    }

    /**
     * For the first line of a connector method, so a path that skips DeviceCapabilities (MCP, scenes, the feature engine)
     * is refused as well: the REST API answers it 422 `unsupported`.
     *
     * @throws UnsupportedOperationException
     */
    public static function assert(Device $device, string $feature): void
    {
        if (!self::enabled($device, $feature)) {
            throw new UnsupportedOperationException("This device does not have the {$feature} feature enabled.");
        }
    }

    /**
     * Turns a feature on or off for one device, or back to its model's setting (null).
     *
     * @throws \InvalidArgumentException an unknown feature, or a device that is not an ASE one
     */
    public static function setOverride(Device $device, string $feature, ?bool $on): void
    {
        if (!in_array($feature, self::FEATURES, true)) {
            throw new \InvalidArgumentException("Unknown ASE feature {$feature}. Known: ".implode(', ', self::FEATURES));
        }
        if (!self::isAse($device)) {
            throw new \InvalidArgumentException("{$device->device_name} is not a B&O ASE device.");
        }

        $overrides = self::overrides($device);
        if ($on === null) {
            unset($overrides[$feature]);
        } else {
            $overrides[$feature] = $on;
        }

        if ($overrides === []) {
            DeviceMeta::where('device_id', $device->id)->where('key', self::OVERRIDE_KEY)->delete();
        } else {
            DeviceMeta::updateOrCreate(['device_id' => $device->id, 'key' => self::OVERRIDE_KEY], ['value' => json_encode($overrides)]);
        }

        $device->unsetRelation('meta');
    }
}
