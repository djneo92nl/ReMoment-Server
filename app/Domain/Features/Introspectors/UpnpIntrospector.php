<?php

namespace App\Domain\Features\Introspectors;

use App\Domain\Features\FeatureDescriptor;
use App\Integrations\Upnp\DeviceDescription;
use App\Models\Device;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Every UPnP service publishes its actions, argument types, allowed values and ranges (the SCPD). Each action becomes
 * an `action` feature with its arguments as parameters; an action without arguments that only reads (`Get…`, `List…`)
 * a readable one. Services and actions the app's contracts already cover (AVTransport, ConnectionManager, volume and
 * mute of RenderingControl) are left out so nothing is listed twice.
 */
final class UpnpIntrospector
{
    private const COVERED_SERVICES = ['AVTransport', 'ConnectionManager'];

    private const COVERED_ACTIONS = ['RenderingControl' => ['GetVolume', 'SetVolume', 'GetMute', 'SetMute', 'ListPresets', 'SelectPreset']];

    private const INT_TYPES = ['ui1', 'ui2', 'ui4', 'i1', 'i2', 'i4', 'int'];

    /** Needs the network (descriptor and SCPDs, GET only); the catalogue keeps the result. @return list<FeatureDescriptor> */
    public static function scan(Device $device): array
    {
        $location = $device->meta()->where('key', 'upnp_location')->value('value')
            ?: (str_contains((string) $device->device_driver, 'Sonos') ? "http://{$device->ip_address}:1400/xml/device_description.xml" : null);
        $description = $location ? DeviceDescription::fetch($location) : null;
        if (!$description) {
            return [];
        }

        $out = [];
        foreach ($description->services as $type => $service) {
            if (!$service['scpd']) {
                continue;
            }
            try {
                $xml = Http::timeout(3)->get($service['scpd'])->body();
            } catch (\Throwable) {
                continue;
            }
            array_push($out, ...self::fromScpd($type, $service['control'], $xml));
        }

        return $out;
    }

    /** @return list<FeatureDescriptor> */
    public static function fromScpd(string $serviceType, string $controlUrl, string $xml): array
    {
        $service = self::serviceName($serviceType);
        if (in_array($service, self::COVERED_SERVICES, true)) {
            return [];
        }

        $dom = new \DOMDocument;
        if ($xml === '' || !@$dom->loadXML($xml)) {
            return [];
        }

        $text = fn (\DOMNode $node, string $tag) => trim($node->getElementsByTagNameNS('*', $tag)->item(0)?->textContent ?? '');

        $variables = [];
        foreach ($dom->getElementsByTagNameNS('*', 'stateVariable') as $variable) {
            $allowed = [];
            foreach ($variable->getElementsByTagNameNS('*', 'allowedValue') as $value) {
                $allowed[] = trim($value->textContent);
            }
            $variables[$text($variable, 'name')] = [
                'type' => $text($variable, 'dataType'),
                'allowed' => $allowed,
                'min' => ($m = $text($variable, 'minimum')) !== '' ? $m : null,
                'max' => ($m = $text($variable, 'maximum')) !== '' ? $m : null,
                'step' => ($m = $text($variable, 'step')) !== '' ? $m : null,
            ];
        }

        $out = [];
        foreach ($dom->getElementsByTagNameNS('*', 'action') as $action) {
            $name = $text($action, 'name');
            if ($name === '' || in_array($name, self::COVERED_ACTIONS[$service] ?? [], true)) {
                continue;
            }

            $in = [];
            foreach ($action->getElementsByTagNameNS('*', 'argument') as $argument) {
                if (strtolower($text($argument, 'direction')) === 'in') {
                    $in[] = ['name' => $text($argument, 'name'), 'variable' => $variables[$text($argument, 'relatedStateVariable')] ?? []];
                }
            }

            $out[] = self::descriptor($service, $serviceType, $controlUrl, $name, $in);
        }

        return $out;
    }

    private static function descriptor(string $service, string $serviceType, string $controlUrl, string $action, array $in): FeatureDescriptor
    {
        $reads = (str_starts_with($action, 'Get') || str_starts_with($action, 'List')) && $in === [];
        $params = [];
        foreach ($in as $argument) {
            $variable = $argument['variable'];
            $type = strtolower($variable['type'] ?? 'string');
            $isInt = in_array($type, self::INT_TYPES, true);
            $param = match (true) {
                $type === 'boolean' => ['type' => 'boolean'],
                ($variable['allowed'] ?? []) !== [] => ['type' => 'enum', 'options' => $variable['allowed']],
                $isInt => array_filter(['type' => 'integer', 'min' => $variable['min'] ?? null, 'max' => $variable['max'] ?? null, 'step' => $variable['step'] ?? null], fn ($v) => $v !== null),
                default => ['type' => 'string'],
            };
            // The instance id is always 0 on a renderer: the user is not asked.
            $params[$argument['name']] = $param + ['label' => Str::headline($argument['name']), 'required' => $argument['name'] !== 'InstanceID'] + ($argument['name'] === 'InstanceID' ? ['default' => '0', 'hidden' => true] : []);
        }

        $safeRead = str_starts_with($action, 'Get') || str_starts_with($action, 'List');

        return new FeatureDescriptor(
            key: "upnp.{$service}.{$action}",
            label: Str::headline($action),
            group: Str::headline($service),
            kind: $reads ? 'readonly' : 'action',
            layer: 'native',
            source: 'introspected',
            readable: $reads,
            writable: !$reads,
            risk: $safeRead ? 'safe' : 'changes_state',
            verified: 'untested',
            help: "UPnP {$service}.{$action}",
            params: $params,
            transport: 'upnp_soap',
            spec: ['control_url' => $controlUrl, 'service_type' => $serviceType, 'action' => $action, 'args' => array_column($in, 'name')],
        );
    }

    private static function serviceName(string $type): string
    {
        return preg_match('/:service:([^:]+):/', $type, $m) ? $m[1] : $type;
    }
}
