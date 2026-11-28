<?php

namespace App\Http\Controllers\Api;

use App\Domain\Features\CustomFeatures;
use App\Domain\Features\FeatureCatalogue;
use App\Domain\Features\FeatureException;
use App\Domain\Features\FeatureRunner;
use App\Domain\Features\RequestConsole;
use App\Http\Controllers\Controller;
use App\Models\AdminToken;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The feature catalogue of a device, open to read and to use; the dangerous ones and everything that edits the catalogue need the admin token (docs/api/device-features.md). */
class DeviceFeatureController extends Controller
{
    public function index(Request $request, Device $device): JsonResponse
    {
        $admin = $this->isAdmin($request);
        $group = $request->query('group');
        $rows = array_filter(FeatureCatalogue::for($device), fn ($row) => ($row['supported'] || $request->boolean('include_unsupported')) && ($group === null || $row['feature']->group === $group));

        return response()->json([
            'data' => array_values(array_map(fn ($row) => $row['feature']->toArray($admin) + ['supported' => $row['supported'], 'reason' => $row['reason']], $rows)),
            'scanned' => FeatureCatalogue::scanned($device),
        ]);
    }

    public function show(Request $request, Device $device, string $key): JsonResponse
    {
        $row = $this->row($device, $key);

        return $row instanceof JsonResponse ? $row : response()->json(['data' => $row['feature']->toArray($this->isAdmin($request)) + ['supported' => $row['supported'], 'reason' => $row['reason']]]);
    }

    /** The current value, read from the device now. */
    public function read(Device $device, string $key): JsonResponse
    {
        $row = $this->row($device, $key);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        return $this->answer(fn () => ['key' => $key, 'value' => FeatureRunner::read($device, $row['feature'])], $row);
    }

    /** Runs the feature: `{"params": {...}}` (a toggle, number, select or text feature takes `{"params": {"value": ...}}`). */
    public function invoke(Request $request, Device $device, string $key): JsonResponse
    {
        $data = $request->validate(['params' => ['sometimes', 'array']]);
        $row = $this->row($device, $key);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        return $this->answer(fn () => ['status' => 'ok', 'key' => $key] + FeatureRunner::invoke($device, $row['feature'], $data['params'] ?? [], $this->isAdmin($request)), $row);
    }

    // --- admin -------------------------------------------------------------------------------------------------

    /** Reads what the device says about itself (GET only) and keeps it in the catalogue. Can take up to a minute on a large device. */
    public function scan(Device $device): JsonResponse
    {
        try {
            return response()->json(['data' => FeatureCatalogue::scan($device)]);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'driver_error', 'message' => 'The device did not respond: '.$e->getMessage()], 502);
        }
    }

    /** One GET to the device's own address. `{path, port?, https?}`. */
    public function console(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate(['path' => ['required', 'string', 'max:500'], 'port' => ['nullable', 'integer', 'min:1', 'max:65535'], 'https' => ['nullable', 'boolean']]);

        try {
            return response()->json(['data' => RequestConsole::get($device, $data['path'], $data['port'] ?? null, (bool) ($data['https'] ?? false))]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
        }
    }

    /** `{label, kind, group?, read?, request?, params?, scope?: device|model}` */
    public function makeCustom(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'], 'kind' => ['required', 'string'], 'group' => ['nullable', 'string', 'max:60'], 'key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_.-]{1,80}$/'],
            'read' => ['nullable', 'array'], 'request' => ['nullable', 'array'], 'params' => ['nullable', 'array'], 'help' => ['nullable', 'string', 'max:300'],
            'scope' => ['nullable', 'in:device,model'],
        ]);

        try {
            $feature = CustomFeatures::make($device, $data, ($data['scope'] ?? 'device') === 'model');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $feature->toArray(true)], 201);
    }

    public function deleteCustom(Device $device, string $key): JsonResponse
    {
        return CustomFeatures::delete($device, $key) ? response()->json(['status' => 'ok']) : response()->json(['error' => 'not_found', 'message' => 'No custom feature with that key.'], 404);
    }

    /** `{hidden?, pinned?, label?, group?, risk?, household_verified?, scope?}` */
    public function override(Request $request, Device $device, string $key): JsonResponse
    {
        $data = $request->validate([
            'hidden' => ['sometimes', 'boolean'], 'pinned' => ['sometimes', 'boolean'], 'label' => ['sometimes', 'nullable', 'string', 'max:120'], 'group' => ['sometimes', 'nullable', 'string', 'max:60'],
            'risk' => ['sometimes', 'nullable', 'string'], 'household_verified' => ['sometimes', 'boolean'], 'scope' => ['nullable', 'in:device,model'],
        ]);

        try {
            $override = CustomFeatures::override($device, $key, $data, ($data['scope'] ?? 'device') === 'model');
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $override->only(['key', 'hidden', 'pinned', 'label', 'group', 'risk', 'household_verified'])]);
    }

    /** The custom features that apply to this device, as JSON to share. */
    public function export(Device $device): JsonResponse
    {
        return response()->json(['data' => CustomFeatures::export($device)]);
    }

    /** `{features: [...]}` from an export: made again for this device's model, through the same rules and the deny-list. */
    public function import(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate(['features' => ['required', 'array', 'max:200'], 'features.*' => ['array']]);

        try {
            return response()->json(['status' => 'ok', 'imported' => CustomFeatures::import($device, $data['features'])]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
        }
    }

    // --- shared ------------------------------------------------------------------------------------------------

    private function isAdmin(Request $request): bool
    {
        $plain = $request->bearerToken();

        return ($plain && AdminToken::findPlain($plain) !== null) || auth()->check();
    }

    /** @return array{feature: \App\Domain\Features\FeatureDescriptor, supported: bool, reason: ?string}|JsonResponse */
    private function row(Device $device, string $key): array|JsonResponse
    {
        $row = FeatureCatalogue::find($device, $key);

        if ($row === null) {
            return response()->json(['error' => 'not_found', 'message' => "This device has no feature {$key}."], 404);
        }
        if (!$row['supported']) {
            return response()->json(['error' => 'unsupported', 'message' => $row['reason'] ?? 'This device does not support that.'], 422);
        }

        return $row;
    }

    private function answer(\Closure $call, array $row): JsonResponse
    {
        try {
            return response()->json($call());
        } catch (FeatureException $e) {
            return response()->json(['error' => $e->error, 'message' => $e->getMessage()], $e->status);
        }
    }
}
