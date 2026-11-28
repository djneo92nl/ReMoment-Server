<?php

namespace App\Domain\Features\Transports;

use App\Domain\Features\FeatureDescriptor;
use App\Domain\Features\FeatureTransport;
use App\Integrations\Common\HttpConnector;
use App\Models\Device;

/**
 * B&O ASE hypermedia: a resource is `{root: {field: value, _capabilities: {...}, _links: {...}}}` and a write puts the
 * whole object back (the device rejects a partial body), then reads it again to see that it was applied
 * (`BluetoothControls` explains why). The spec holds `path`, `root` and `field`.
 */
final class AseTransport implements FeatureTransport
{
    public function read(Device $device, FeatureDescriptor $feature): mixed
    {
        return $this->resource($device, $feature)[$feature->spec['field']] ?? null;
    }

    public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed
    {
        $value = $this->cast($feature, $params['value'] ?? null);
        $body = $this->resource($device, $feature);

        if (!array_key_exists($feature->spec['field'], $body)) {
            throw new \RuntimeException("The device no longer has {$feature->spec['field']} at {$feature->spec['path']}.");
        }

        // The whole object goes back, without what the device says about itself.
        $body = array_filter($body, fn ($key) => !str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_KEY);
        $body[$feature->spec['field']] = $value;

        $client = $this->client($device);
        $client->putStrict($feature->spec['path'], [$feature->spec['root'] => $body]);

        $applied = $this->resource($device, $feature)[$feature->spec['field']] ?? null;
        if ($applied !== $value && (string) $applied !== (string) $value) {
            throw new \RuntimeException('The device did not apply the change.');
        }

        return $applied;
    }

    /** @return array<string, mixed> the root object of the resource */
    private function resource(Device $device, FeatureDescriptor $feature): array
    {
        return $this->client($device)->getStrict($feature->spec['path'])[$feature->spec['root']] ?? [];
    }

    private function client(Device $device): HttpConnector
    {
        try {
            $driver = $device->driver;
            if (method_exists($driver, 'deviceApiClient') && ($client = $driver->deviceApiClient()) instanceof HttpConnector) {
                return $client;
            }
        } catch (\Throwable) {
            // fall through to a plain client
        }

        return new HttpConnector("http://{$device->ip_address}:8080/");
    }

    private function cast(FeatureDescriptor $feature, mixed $value): mixed
    {
        return match ($feature->spec['type'] ?? 'string') {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $value,
            'number' => $value + 0,
            default => (string) $value,
        };
    }
}
