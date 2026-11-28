<?php

namespace App\Domain\Features;

use App\Domain\Device\DeviceDiagnose;
use App\Models\Device;
use Illuminate\Support\Facades\Http;

/**
 * The GET-only request console (admin): one GET to the device's own address, to find what a feature should be. The
 * host is always the device's, the port one of its known ports, the method always GET (the device-lab rule), and
 * secrets in a JSON answer are replaced.
 */
final class RequestConsole
{
    private const MAX_BODY = 65536;

    private const SENSITIVE_KEY = '/pass|token|secret|psk|api_?key|credential/i';

    /** @return array{status: int, ms: int, url: string, content_type: ?string, json: mixed, body: ?string, truncated: bool} */
    public static function get(Device $device, string $path, ?int $port = null, bool $https = false): array
    {
        if (!$device->ip_address) {
            throw new \InvalidArgumentException('A virtual device has no address.');
        }
        if ($path === '' || !str_starts_with($path, '/') || str_contains($path, '://') || str_starts_with($path, '//') || preg_match('/[\s\x00-\x1f]/', $path)) {
            throw new \InvalidArgumentException('The path must start with / and stay on the device.');
        }

        $ports = DeviceDiagnose::ports($device);
        $port ??= $ports[0];
        if (!in_array($port, [...$ports, 80, 443], true)) {
            throw new \InvalidArgumentException('That port is not one of the device\'s ports ('.implode(', ', $ports).', 80, 443).');
        }

        $url = ($https || $port === 443 ? 'https' : 'http')."://{$device->ip_address}:{$port}{$path}";
        $started = microtime(true);

        try {
            $response = Http::withoutVerifying()->timeout(5)->get($url);
        } catch (\Throwable $e) {
            return ['status' => 0, 'ms' => (int) round((microtime(true) - $started) * 1000), 'url' => $url, 'content_type' => null, 'json' => null, 'body' => $e->getMessage(), 'truncated' => false];
        }

        $body = $response->body();
        $json = $response->json();

        return [
            'status' => $response->status(),
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'url' => $url,
            'content_type' => $response->header('Content-Type') ?: null,
            'json' => is_array($json) ? self::redact($json) : null,
            'body' => is_array($json) ? null : mb_substr($body, 0, self::MAX_BODY),
            'truncated' => strlen($body) > self::MAX_BODY,
        ];
    }

    private static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }
}
