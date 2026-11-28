<?php

namespace App\Domain\Features;

use App\Models\Device;

/** Declarative features from `config/features.php` `manifests`, chosen by a fragment of the device's driver class and an optional model list. */
final class Manifests
{
    /** @return list<FeatureDescriptor> */
    public static function for(Device $device): array
    {
        $out = [];

        foreach ((array) config('features.manifests', []) as $fragment => $manifest) {
            if (!str_contains((string) $device->device_driver, (string) $fragment)) {
                continue;
            }
            if (isset($manifest['models']) && !in_array($device->device_product_type, $manifest['models'], true)) {
                continue;
            }

            foreach ($manifest['features'] ?? [] as $feature) {
                $readable = isset($feature['read']);
                $writable = isset($feature['request']);
                $params = $feature['params'] ?? ($feature['kind'] === 'toggle' ? ['value' => ['type' => 'boolean', 'required' => true]] : []);

                $out[] = FeatureDescriptor::fromArray($feature + [
                    'layer' => 'native',
                    'source' => 'manifest',
                    'readable' => $readable,
                    'writable' => $writable,
                    'risk' => $writable ? 'changes_state' : 'safe',
                    'transport' => $manifest['transport'] ?? 'http_json',
                    'params' => $params,
                    'spec' => array_intersect_key($feature, array_flip(['read', 'request'])) + array_diff_key($manifest, ['features' => 1, 'models' => 1, 'transport' => 1]),
                ]);
            }
        }

        return $out;
    }
}
