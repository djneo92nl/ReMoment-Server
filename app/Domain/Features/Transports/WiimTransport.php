<?php

namespace App\Domain\Features\Transports;

use App\Domain\Features\FeatureDescriptor;
use App\Domain\Features\FeatureTransport;
use App\Domain\Features\JsonPointer;
use App\Integrations\Wiim\WiimClient;
use App\Models\Device;

/**
 * The LinkPlay HTTP API of a WiiM through its own client. `read` is `{command, pointer?, map?}`, `request` is
 * `{command}` with `{param}` placeholders, or `{command: '{value}', values: {true: 'EQOn', false: 'EQOff'}}` for a toggle.
 */
final class WiimTransport implements FeatureTransport
{
    public function read(Device $device, FeatureDescriptor $feature): mixed
    {
        $read = $feature->spec['read'] ?? [];
        $client = WiimClient::forDevice($device);

        if (isset($read['pointer'])) {
            $value = JsonPointer::get($client->json($read['command']) ?? [], $read['pointer']);
        } else {
            $value = $client->raw($read['command']);
        }

        return isset($read['map'], $value) && array_key_exists((string) $value, $read['map']) ? $read['map'][(string) $value] : $value;
    }

    public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed
    {
        $request = $feature->spec['request'] ?? [];
        $command = (string) $request['command'];

        if (isset($request['values'])) {
            $key = filter_var($params['value'] ?? null, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            $command = $request['values'][$key] ?? throw new \InvalidArgumentException('Unknown value.');
        }

        foreach ($params as $name => $value) {
            $command = str_replace('{'.$name.'}', (string) $value, $command);
        }

        if (preg_match('/\{\w+\}/', $command)) {
            throw new \InvalidArgumentException('A parameter is missing.');
        }

        return WiimClient::forDevice($device)->raw($command);
    }
}
