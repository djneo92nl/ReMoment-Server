<?php

namespace App\Domain\Features;

use App\Models\Device;
use App\Models\DeviceFeature;
use App\Models\FeatureOverride;
use Illuminate\Support\Str;

/** Features an admin made from the console, and the overrides on any feature (docs/architecture/device-features.md). */
final class CustomFeatures
{
    /**
     * @param  array<string, mixed>  $data  label, group?, kind, read? {path, pointer?, port?, scheme?}, request? {method, path, body?, query?}, params?, help?
     * @param  bool  $forModel  every device of this model, not just this one
     */
    public static function make(Device $device, array $data, bool $forModel = false): FeatureDescriptor
    {
        $kind = in_array($data['kind'] ?? null, FeatureDescriptor::KINDS, true) ? $data['kind'] : throw new \InvalidArgumentException('Unknown kind.');
        $read = $data['read'] ?? null;
        $request = $data['request'] ?? null;

        if ($read === null && $request === null) {
            throw new \InvalidArgumentException('A feature needs something to read or something to send.');
        }
        foreach (array_filter([$read, $request]) as $call) {
            if (empty($call['path']) || !str_starts_with((string) $call['path'], '/') || str_contains((string) $call['path'], '://')) {
                throw new \InvalidArgumentException('A path must start with / and stay on the device.');
            }
        }
        if ($request !== null && !in_array(strtoupper($request['method'] ?? ''), ['POST', 'PUT', 'PATCH', 'DELETE', 'GET'], true)) {
            throw new \InvalidArgumentException('Unknown method.');
        }
        if ($kind === 'readonly' && $request !== null) {
            throw new \InvalidArgumentException('A read-only feature has no request.');
        }

        $label = trim((string) ($data['label'] ?? ''));
        if ($label === '') {
            throw new \InvalidArgumentException('A feature needs a label.');
        }

        $params = $data['params'] ?? match ($kind) {
            'toggle' => ['value' => ['type' => 'boolean', 'required' => true]],
            'number' => ['value' => ['type' => 'number', 'required' => true]],
            'text' => ['value' => ['type' => 'string', 'required' => true]],
            default => [],
        };

        $feature = new FeatureDescriptor(
            key: 'custom.'.($data['key'] ?? Str::slug($label, '_')),
            label: $label,
            group: trim((string) ($data['group'] ?? 'Custom')) ?: 'Custom',
            kind: $kind,
            layer: 'native',
            source: 'custom',
            readable: $read !== null,
            writable: $request !== null,
            risk: $request !== null ? 'changes_state' : 'safe',
            verified: 'untested',
            help: $data['help'] ?? 'Made in the request console.',
            params: $params,
            transport: 'http_json',
            spec: array_filter([
                'read' => $read ? array_intersect_key($read, array_flip(['path', 'pointer'])) : null,
                'request' => $request ? array_intersect_key($request, array_flip(['method', 'path', 'query', 'body'])) : null,
                'port' => $read['port'] ?? $request['port'] ?? null,
                'scheme' => $read['scheme'] ?? $request['scheme'] ?? null,
                'insecure' => true,
            ], fn ($v) => $v !== null),
        );

        // Dangerous by the deny-list means the admin token for every call: it is kept in the stored descriptor.
        $feature = DenyList::apply($feature);

        DeviceFeature::updateOrCreate(
            ['device_id' => $forModel ? null : $device->id, 'model' => $forModel ? $device->device_product_type : null, 'key' => $feature->key],
            ['descriptor' => $feature->toArray(true)],
        );

        return $feature;
    }

    public static function delete(Device $device, string $key): bool
    {
        return DeviceFeature::where('key', $key)
            ->where(fn ($q) => $q->where('device_id', $device->id)->orWhere(fn ($q) => $q->whereNull('device_id')->where('model', $device->device_product_type)))
            ->delete() > 0;
    }

    /** @param  array<string, mixed>  $data  hidden, pinned, label, group, risk, household_verified */
    public static function override(Device $device, string $key, array $data, bool $forModel = false): FeatureOverride
    {
        $allowed = array_intersect_key($data, array_flip(['hidden', 'pinned', 'label', 'group', 'risk', 'household_verified']));
        if (isset($allowed['risk']) && !in_array($allowed['risk'], FeatureDescriptor::RISKS, true)) {
            throw new \InvalidArgumentException('Unknown risk.');
        }

        return tap(FeatureOverride::updateOrCreate(
            ['device_id' => $forModel ? null : $device->id, 'model' => $forModel ? $device->device_product_type : null, 'key' => $key],
            $allowed,
        ))->refresh();
    }

    /** @return list<array<string, mixed>> the custom features of a model (or of one device) as JSON to share */
    public static function export(Device $device): array
    {
        return DeviceFeature::query()
            ->where(fn ($q) => $q->where('device_id', $device->id)->orWhere(fn ($q) => $q->whereNull('device_id')->where('model', $device->device_product_type)))
            ->get()->map(fn (DeviceFeature $row) => $row->descriptor)->all();
    }

    /** @param  list<array<string, mixed>>  $features  @return int how many were imported (for this model) */
    public static function import(Device $device, array $features): int
    {
        $count = 0;
        foreach ($features as $descriptor) {
            // Re-made through make(): the request console's rules and the deny-list apply to imported features too.
            $spec = $descriptor['spec'] ?? [];
            self::make($device, [
                'key' => preg_replace('/^custom\./', '', (string) ($descriptor['key'] ?? '')) ?: null,
                'label' => $descriptor['label'] ?? '', 'group' => $descriptor['group'] ?? null, 'kind' => $descriptor['kind'] ?? '',
                'help' => $descriptor['help'] ?? null, 'params' => $descriptor['params'] ?? null,
                'read' => isset($spec['read']) ? $spec['read'] + array_filter(['port' => $spec['port'] ?? null, 'scheme' => $spec['scheme'] ?? null]) : null,
                'request' => isset($spec['request']) ? $spec['request'] + array_filter(['port' => $spec['port'] ?? null, 'scheme' => $spec['scheme'] ?? null]) : null,
            ], forModel: true);
            $count++;
        }

        return $count;
    }
}
