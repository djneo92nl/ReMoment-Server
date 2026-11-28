<?php

namespace App\Http\Controllers\Api;

use App\Domain\Rooms\Rooms;
use App\Http\Controllers\Controller;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rooms (docs/api/rooms.md). Open like multiroom presets: no admin token, the same as the web page. */
class RoomController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Rooms::all()->map(fn (Room $r) => Rooms::toArray($r))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => Rooms::toArray(Rooms::create($request->validate($this->rules(true))))], 201);
    }

    public function show(Room $room): JsonResponse
    {
        return response()->json(['data' => Rooms::toArray($room->load('devices'))]);
    }

    public function update(Request $request, Room $room): JsonResponse
    {
        return response()->json(['data' => Rooms::toArray(Rooms::update($room, $request->validate($this->rules(false))))]);
    }

    public function destroy(Room $room): JsonResponse
    {
        Rooms::delete($room);

        return response()->json(['status' => 'ok']);
    }

    /** Every device of the room to one volume, each held to its limits; `partial` when some failed. */
    public function volume(Request $request, Room $room): JsonResponse
    {
        $request->validate(['volume' => ['required', 'integer', 'min:0', 'max:100']]);

        return $this->answer(Rooms::setVolume($room->load('devices'), $request->integer('volume')));
    }

    public function pause(Room $room): JsonResponse
    {
        return $this->answer(Rooms::pause($room->load('devices')));
    }

    /** 502 `driver_error` when nothing worked, else 200 with the per-device lists. */
    private function answer(array $result): JsonResponse
    {
        if ($result['status'] === 'failed') {
            return response()->json(['error' => 'driver_error', 'message' => 'No device of the room answered.'] + $result, 502);
        }

        return response()->json($result);
    }

    private function rules(bool $required): array
    {
        return [
            'name' => [$required ? 'required' : 'sometimes', 'string', 'max:100'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/'],
            'max_volume' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'device_ids' => ['sometimes', 'array'],
            'device_ids.*' => ['integer', 'distinct', 'exists:devices,id'],
        ];
    }
}
