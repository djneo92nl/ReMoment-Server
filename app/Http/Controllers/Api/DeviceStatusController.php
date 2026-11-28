<?php

namespace App\Http\Controllers\Api;

use App\Domain\Device\DeviceCapabilityReasons;
use App\Domain\Device\DeviceDiagnose;
use App\Domain\Device\DeviceDiagnostics;
use App\Domain\Device\DeviceEvents;
use App\Domain\Device\DeviceStatus;
use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Health, status and the event log of devices, open like the device list (docs/api/devices-technical.md). */
class DeviceStatusController extends Controller
{
    /** The fleet at a glance: counts per state, one entry per problem, one `ok` flag. */
    public function health(): JsonResponse
    {
        return response()->json(['data' => DeviceStatus::fleet()]);
    }

    public function status(Device $device): JsonResponse
    {
        return response()->json(['data' => DeviceStatus::for($device)]);
    }

    /** The timeline, newest first, cursor paged (`next_cursor` is the id to pass as `cursor`). */
    public function events(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate([
            'kinds' => ['nullable', 'string', 'max:200'],
            'since' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'integer', 'min:1'],
        ]);

        $kinds = isset($data['kinds']) ? array_values(array_intersect(explode(',', $data['kinds']), DeviceEvents::KINDS)) : null;
        $limit = (int) ($data['limit'] ?? 50);
        $rows = DeviceEvents::recent($device->id, $kinds ?: null, isset($data['since']) ? \Illuminate\Support\Carbon::parse($data['since']) : null, $limit + 1, $data['cursor'] ?? null);
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map->toApi()->values(),
            'next_cursor' => $more ? $rows->last()->id : null,
        ]);
    }

    /** Every capability with whether the device has it and why. */
    public function capabilities(Device $device): JsonResponse
    {
        return response()->json(['data' => DeviceCapabilityReasons::for($device)]);
    }

    // --- admin (admin token) ---------------------------------------------------------------------------------

    /** Everything the technical page shows: meta, cache keys, ports, IP history, timings, driver lint. */
    public function diagnostics(Device $device): JsonResponse
    {
        return response()->json(['data' => DeviceDiagnostics::for($device)]);
    }

    /** Runs the reachability ladder now (up to about ten seconds on a dead address). */
    public function diagnose(Device $device): JsonResponse
    {
        return response()->json(['data' => DeviceDiagnose::run($device)]);
    }

    public function restartListener(Device $device): JsonResponse
    {
        DeviceDiagnostics::restartListener($device);

        return response()->json(['status' => 'ok'], 202);
    }

    public function refresh(Device $device): JsonResponse
    {
        try {
            return response()->json(['status' => 'ok'] + DeviceDiagnostics::refresh($device));
        } catch (\Throwable $e) {
            return response()->json(['error' => 'driver_error', 'message' => 'The device did not respond: '.$e->getMessage()], 502);
        }
    }

    public function rediscover(Device $device): JsonResponse
    {
        return response()->json(['data' => DeviceDiagnostics::rediscover($device)]);
    }
}
