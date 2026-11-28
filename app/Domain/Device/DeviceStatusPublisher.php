<?php

namespace App\Domain\Device;

use App\Models\Device;
use App\Services\MqttService;
use Illuminate\Support\Facades\Cache;

/**
 * Publishes `remoment/player/{id}/status` (retained) and the fleet summary `remoment/server/devices` (retained),
 * only when the payload differs from the last one published. Called from the event writer, so it costs nothing extra.
 */
final class DeviceStatusPublisher
{
    public const FLEET_TOPIC = 'remoment/server/devices';

    public static function publish(int $deviceId): void
    {
        $device = Device::find($deviceId);
        if (!$device) {
            return;
        }

        $status = DeviceStatus::for($device);
        $payload = [
            'state' => $status['state'],
            'listener' => $status['listener']['state'] ?? ($status['listener']['running'] ? 'running' : null),
            'problem' => $status['problem'],
            'uptime_h24' => $status['uptime']['h24'],
            'flaps_24h' => $status['flaps_24h'],
            'expected_offline' => $status['expected_offline'],
        ];

        self::once("device-status:{$deviceId}", "remoment/player/{$deviceId}/status", $payload);
        self::once('device-status:fleet', self::FLEET_TOPIC, array_diff_key(DeviceStatus::fleet(), ['problems' => 1]) + ['problem_ids' => array_column(DeviceStatus::fleet()['problems'], 'device_id')]);
    }

    private static function once(string $dedupeKey, string $topic, array $payload): void
    {
        $json = json_encode($payload);
        if (Cache::get($dedupeKey) === md5($json)) {
            return;
        }
        Cache::forever($dedupeKey, md5($json));
        app(MqttService::class)->publish($topic, $json, retain: true);
    }
}
