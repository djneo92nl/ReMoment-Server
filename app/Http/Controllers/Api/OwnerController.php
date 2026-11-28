<?php

namespace App\Http\Controllers\Api;

use App\Domain\Owner\CurrentOwner;
use App\Domain\Owner\Owners;
use App\Http\Controllers\Controller;
use App\Models\LibraryOwner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Library owners (docs/api/owners.md). Listing and choosing are open like the rest of the API; creating, changing and
 * deleting is the admin's (`admin.token`). An owner is not an account: it never grants admin rights.
 */
class OwnerController extends Controller
{
    public function __construct(private Owners $owners) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => LibraryOwner::orderBy('is_house')->orderBy('name')->get()->map->toApi()->values()]);
    }

    /** Who this request is (from `X-Owner`, an owner token or the web cookie): `data` is null for a guest. */
    public function current(CurrentOwner $current): JsonResponse
    {
        return response()->json(['data' => $current->get()?->toApi()]);
    }

    /** A PIN-protected owner on an app: the PIN for a token (`Authorization: Bearer rmo_...`), rate limited. */
    public function login(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate(['pin' => ['nullable', 'string', 'max:20'], 'device_name' => ['nullable', 'string', 'max:100']]);
        $owner = LibraryOwner::where('slug', $slug)->first();
        if ($owner === null) {
            return response()->json(['error' => 'not_found', 'message' => 'Unknown owner.'], 404);
        }

        $result = $this->owners->checkPin($owner, $data['pin'] ?? null, (string) $request->ip());
        if (is_int($result)) {
            return response()->json(['error' => 'too_many_attempts', 'message' => "Too many attempts. Try again in {$result} seconds.", 'retry_after' => $result], 429, ['Retry-After' => $result]);
        }
        if ($result === false) {
            return response()->json(['error' => 'invalid_pin', 'message' => 'The PIN is incorrect.'], 401);
        }

        [$token, $plain] = $this->owners->issueToken($owner, $data['device_name'] ?? null);

        return response()->json(['token' => $plain, 'token_id' => $token->id, 'owner' => $owner->toApi()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'pin' => ['nullable', 'string', 'max:20'], 'color' => ['nullable', 'string', 'max:7']]);

        try {
            $owner = $this->owners->create($data['name'], $data['pin'] ?? null, $data['color'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $owner->toApi()], 201);
    }

    public function update(Request $request, LibraryOwner $owner): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'], 'pin' => ['sometimes', 'nullable', 'string', 'max:20'], 'clear_pin' => ['sometimes', 'boolean'],
            'color' => ['sometimes', 'nullable', 'string', 'max:7'], 'exposed' => ['sometimes', 'boolean'],
        ]);

        try {
            $owner = $this->owners->update($owner, $data);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $owner->toApi()]);
    }

    public function destroy(LibraryOwner $owner): JsonResponse
    {
        if (!$this->owners->delete($owner)) {
            return response()->json(['error' => 'unsupported', 'message' => 'The House owner cannot be deleted.'], 422);
        }

        return response()->json(['status' => 'ok']);
    }
}
