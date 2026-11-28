<?php

namespace App\Domain\Features\Transports;

use App\Domain\Features\FeatureDescriptor;
use App\Domain\Features\FeatureTransport;
use App\Domain\Features\JsonPointer;
use App\Models\Device;
use Illuminate\Support\Facades\Http;

/**
 * A plain HTTP call with a JSON answer, for features made in the request console or written as a manifest. The host is
 * always the device's address; the spec holds `scheme`, `port`, `insecure`, `read` and `request`, each
 * `{method, path, query?, body?, pointer?}` with `{param}` placeholders. No credentials: a device that needs a login
 * needs its driver (a PHP feature), not this.
 */
final class HttpJsonTransport implements FeatureTransport
{
    public function read(Device $device, FeatureDescriptor $feature): mixed
    {
        $read = $feature->spec['read'] ?? [];
        $response = $this->send($device, $feature, ['method' => 'GET'] + $read, []);

        return JsonPointer::get($response->json() ?? $response->body(), $read['pointer'] ?? null);
    }

    public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed
    {
        $request = $feature->spec['request'] ?? [];
        $response = $this->send($device, $feature, $request, $params);

        return $response->json() ?? ($response->body() !== '' ? $response->body() : 'OK');
    }

    private function send(Device $device, FeatureDescriptor $feature, array $call, array $params): \Illuminate\Http\Client\Response
    {
        $spec = $feature->spec;
        $path = '/'.ltrim($this->fill((string) ($call['path'] ?? '/'), $params), '/');

        // The path never names another host.
        if (str_contains($path, '://') || str_starts_with($path, '//')) {
            throw new \InvalidArgumentException('The path must be on the device.');
        }

        $url = ($spec['scheme'] ?? 'http').'://'.$device->ip_address.(isset($spec['port']) ? ':'.(int) $spec['port'] : '').$path;
        $http = Http::timeout(5)->acceptJson();
        if (!empty($spec['insecure'])) {
            $http = $http->withoutVerifying();
        }

        $query = array_map(fn ($v) => is_string($v) ? $this->fill($v, $params) : $v, (array) ($call['query'] ?? []));
        $method = strtoupper($call['method'] ?? 'GET');
        $body = $this->fillAll($call['body'] ?? [], $params);

        $response = $method === 'GET'
            ? $http->get($url, $query)
            : $http->send($method, $url, ['query' => $query, 'json' => $body]);

        if (!$response->successful()) {
            throw new \RuntimeException("The device answered {$response->status()}.");
        }

        return $response;
    }

    private function fillAll(mixed $value, array $params): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => $this->fillAll($v, $params), $value);
        }

        // A value that is exactly one placeholder keeps its type (a number stays a number).
        if (is_string($value) && preg_match('/^\{(\w+)\}$/', $value, $m) && array_key_exists($m[1], $params)) {
            return $params[$m[1]];
        }

        return is_string($value) ? $this->fill($value, $params) : $value;
    }

    private function fill(string $text, array $params): string
    {
        foreach ($params as $name => $value) {
            $text = str_replace('{'.$name.'}', rawurlencode((string) (is_bool($value) ? (int) $value : $value)), $text);
        }

        if (preg_match('/\{\w+\}/', $text)) {
            throw new \InvalidArgumentException('A parameter is missing.');
        }

        return $text;
    }
}
