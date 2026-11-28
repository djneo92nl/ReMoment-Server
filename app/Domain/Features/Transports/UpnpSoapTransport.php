<?php

namespace App\Domain\Features\Transports;

use App\Domain\Features\FeatureDescriptor;
use App\Domain\Features\FeatureTransport;
use App\Integrations\Common\UpnpSoap;
use App\Models\Device;

/** A UPnP action over SOAP. The spec holds `control_url`, `service_type`, `action` and `args` (the in-arguments in the order the action defines them). */
final class UpnpSoapTransport implements FeatureTransport
{
    public function read(Device $device, FeatureDescriptor $feature): mixed
    {
        $out = $this->call($device, $feature, []);

        return count($out) === 1 ? array_values($out)[0] : $out;
    }

    public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed
    {
        $out = $this->call($device, $feature, $params);

        return $out === [] ? 'OK' : (count($out) === 1 ? array_values($out)[0] : $out);
    }

    /** @return array<string, string> */
    private function call(Device $device, FeatureDescriptor $feature, array $params): array
    {
        $spec = $feature->spec;

        // The control URL is the device's own: a stored URL for another host is refused.
        if (parse_url((string) $spec['control_url'], PHP_URL_HOST) !== parse_url('http://'.$device->ip_address, PHP_URL_HOST)) {
            throw new \RuntimeException('The control address does not belong to this device.');
        }

        $arguments = [];
        foreach ($spec['args'] ?? [] as $name) {
            $arguments[$name] = $params[$name] ?? '';
        }

        return (new UpnpSoap($spec['control_url'], $spec['service_type']))->call($spec['action'], $arguments);
    }
}
