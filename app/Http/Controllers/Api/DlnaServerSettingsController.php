<?php

namespace App\Http\Controllers\Api;

use App\Domain\DlnaServer\DlnaServerSettings;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings of ReMoment as a DLNA MediaServer for apps (admin token): switch on/off, name. */
class DlnaServerSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['sometimes', 'boolean'], 'name' => ['sometimes', 'nullable', 'string', 'max:60']]);

        if (array_key_exists('enabled', $data)) {
            Setting::set(DlnaServerSettings::ENABLED, $data['enabled'] ? '1' : '0');
        }
        if (array_key_exists('name', $data)) {
            Setting::set(DlnaServerSettings::NAME, trim((string) $data['name']));
        }

        return response()->json($this->state());
    }

    private function state(): array
    {
        return ['enabled' => DlnaServerSettings::enabled(), 'name' => DlnaServerSettings::friendlyName(), 'udn' => DlnaServerSettings::udn()];
    }
}
