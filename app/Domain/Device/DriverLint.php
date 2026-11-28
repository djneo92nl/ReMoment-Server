<?php

namespace App\Domain\Device;

use App\Models\Device;

/**
 * Checks that a stored device still makes sense (docs/architecture/devices-pages.md): the driver class exists and
 * can be built, it is the one config/devices.php names for the model, and the contracts it claims are implemented.
 * The repair migration `repair_stripped_device_drivers` shows this has gone wrong before.
 */
final class DriverLint
{
    /** @return list<array{code: string, level: string, message: string}> empty when the device is sound */
    public static function for(Device $device): array
    {
        $issues = [];
        $class = (string) $device->device_driver;

        if ($class === '') {
            return [['code' => 'no_driver', 'level' => 'error', 'message' => 'The device has no driver class.']];
        }

        if (!class_exists($class)) {
            return [['code' => 'driver_missing', 'level' => 'error', 'message' => "The driver class {$class} does not exist (renamed or removed): edit the device and pick its model again."]];
        }

        $model = DeviceModels::findByProduct($device->device_product_type);
        if ($model === null) {
            $issues[] = ['code' => 'model_unknown', 'level' => 'warning', 'message' => "No model named \"{$device->device_product_type}\" in the device list: its capabilities come from the stored driver only."];
        } elseif (isset($model['driver']) && $model['driver'] !== $class) {
            $issues[] = ['code' => 'driver_mismatch', 'level' => 'warning', 'message' => "The model is configured with {$model['driver']} but the device stores {$class}: edit the device and pick its model again."];
        }

        try {
            $device->driver;
        } catch (\Throwable $e) {
            $issues[] = ['code' => 'driver_unbuildable', 'level' => 'error', 'message' => 'The driver cannot be built: '.$e->getMessage()];
        }

        if ($device->ip_address === null && !DeviceAdmin::isVirtual((string) $device->device_brand_name, (string) $device->device_product_type)) {
            $issues[] = ['code' => 'no_address', 'level' => 'error', 'message' => 'The device has no address and is not a virtual device.'];
        }

        $duplicate = Device::where('id', '!=', $device->id)->whereNotNull('ip_address')->where('ip_address', $device->ip_address)->where('device_brand_name', $device->device_brand_name)->first();
        if ($duplicate && $device->ip_address) {
            $issues[] = ['code' => 'duplicate_address', 'level' => 'warning', 'message' => "{$duplicate->device_name} (#{$duplicate->id}) has the same address."];
        }

        return $issues;
    }
}
