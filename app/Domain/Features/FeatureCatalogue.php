<?php

namespace App\Domain\Features;

use App\Domain\Features\Introspectors\AseIntrospector;
use App\Domain\Features\Introspectors\UpnpIntrospector;
use App\Integrations\Contracts\ExposesFeaturesInterface;
use App\Models\Device;
use App\Models\DeviceFeature;
use App\Models\FeatureOverride;
use Illuminate\Support\Facades\Cache;

/**
 * Everything a device can do or tell, in one list (docs/architecture/device-features.md). Layer A: the contract
 * operations (`ContractMap`). Layer B: native features from four sources, strongest first: a driver's PHP
 * descriptors, manifests (`config/features.php`), custom features of the household, and what the device says about
 * itself (introspection, kept in the cache by `scan()` and never read per request). Then the deny-list and the
 * household's overrides. The catalogue never calls the device.
 */
final class FeatureCatalogue
{
    /**
     * @return list<array{feature: FeatureDescriptor, supported: bool, reason: ?string}>
     */
    public static function for(Device $device): array
    {
        $native = [];
        foreach ([self::introspected($device), self::custom($device), Manifests::for($device), self::php($device)] as $source) {
            foreach ($source as $feature) {
                $native[$feature->key] = $feature;   // a stronger source comes later and replaces
            }
        }

        $overrides = self::overrides($device);
        $rows = [];

        foreach (ContractMap::descriptorsFor($device) as $feature) {
            $supported = (bool) ($feature->spec['supported'] ?? false);
            $rows[] = ['feature' => $feature, 'supported' => $supported, 'reason' => $supported ? null : 'The driver does not implement '.($feature->spec['capability'] ?? 'it').' for this device.'];
        }

        foreach ($native as $feature) {
            if (DenyList::hidden($feature)) {
                continue;
            }
            $feature = DenyList::apply($feature);
            if (($override = $overrides[$feature->key] ?? null) !== null) {
                if ($override->hidden) {
                    continue;
                }
                $feature = DenyList::apply($feature->with(array_filter([
                    'label' => $override->label,
                    'group' => $override->group,
                    'risk' => $override->risk,
                    'pinned' => $override->pinned,
                    'verified' => $override->household_verified && $feature->verified !== 'hardware' ? 'household' : null,
                ], fn ($v) => $v !== null && $v !== false)));
            }
            $rows[] = ['feature' => $feature, 'supported' => true, 'reason' => null];
        }

        return $rows;
    }

    public static function find(Device $device, string $key): ?array
    {
        foreach (self::for($device) as $row) {
            if ($row['feature']->key === $key) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Reads what the device says about itself (GET only) and keeps it. ASE hypermedia and UPnP SCPDs; a device with
     * neither gets nothing here (manifests and custom features still apply).
     *
     * @return array{count: int, sources: list<string>}
     */
    public static function scan(Device $device): array
    {
        $found = [];
        $sources = [];

        foreach (['ase' => [AseIntrospector::class, 'BangOlufsen'], 'upnp' => [UpnpIntrospector::class, null]] as $name => [$class, $brand]) {
            if ($brand !== null && !str_contains((string) $device->device_driver, $brand)) {
                continue;
            }
            $features = $class::scan($device);
            if ($features !== []) {
                $sources[] = $name;
                array_push($found, ...$features);
            }
        }

        Cache::forever(self::cacheKey($device), array_map(fn (FeatureDescriptor $f) => $f->toArray(true), $found));

        return ['count' => count($found), 'sources' => $sources];
    }

    public static function forgetScan(Device $device): void
    {
        Cache::forget(self::cacheKey($device));
    }

    public static function scanned(Device $device): bool
    {
        return Cache::has(self::cacheKey($device));
    }

    /** @return list<FeatureDescriptor> */
    public static function introspected(Device $device): array
    {
        return array_map(fn (array $row) => FeatureDescriptor::fromArray($row + ['source' => 'introspected']), Cache::get(self::cacheKey($device), []));
    }

    /** @return list<FeatureDescriptor> */
    private static function custom(Device $device): array
    {
        return DeviceFeature::query()
            ->where(fn ($q) => $q->where('device_id', $device->id)->orWhere(fn ($q) => $q->whereNull('device_id')->where('model', $device->device_product_type)))
            ->orderByRaw('device_id is null desc')   // a device's own replaces its model's
            ->get()
            ->map(fn (DeviceFeature $row) => FeatureDescriptor::fromArray(['source' => 'custom', 'layer' => 'native'] + $row->descriptor))
            ->all();
    }

    /** @return list<FeatureDescriptor> */
    private static function php(Device $device): array
    {
        try {
            $driver = $device->driver;
        } catch (\Throwable) {
            return [];
        }

        return $driver instanceof ExposesFeaturesInterface
            ? array_map(fn (FeatureDescriptor $f) => $f->with(['source' => 'php', 'transport' => 'php']), $driver->features())
            : [];
    }

    /** @return array<string, FeatureOverride> by key; a device's own override replaces its model's */
    private static function overrides(Device $device): array
    {
        $out = [];
        foreach (FeatureOverride::query()
            ->where(fn ($q) => $q->where('device_id', $device->id)->orWhere(fn ($q) => $q->whereNull('device_id')->where('model', $device->device_product_type)))
            ->orderByRaw('device_id is not null')
            ->get() as $row) {
            $out[$row->key] = $row;
        }

        return $out;
    }

    private static function cacheKey(Device $device): string
    {
        return "features:introspected:{$device->id}";
    }
}
