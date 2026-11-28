<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PeerRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The approval handshake between two ReMoment servers (docs/api/peer-requests.md). The importing server asks (open, rate
 * limited: nothing happens until this server's admin approves), then polls with its secret and receives an admin token once.
 * The admin side lists and decides under `admin.token`.
 */
class PeerRequestController extends Controller
{
    /** Asks for access. Anyone on the network may ask; only the admin's approval gives anything. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        if (PeerRequest::pending()->count() >= 10) {
            return response()->json(['error' => 'too_many_requests', 'message' => 'Too many requests are waiting for approval.'], 429);
        }

        [$peer, $secret] = PeerRequest::open($data['name'], $request->ip());

        return response()->json(['id' => $peer->id, 'secret' => $secret, 'status' => PeerRequest::PENDING, 'expires_in' => PeerRequest::TTL_MINUTES * 60], 202);
    }

    /** The importer's poll: `X-Peer-Secret` header. Approved: the token, once. */
    public function show(Request $request, string $id): JsonResponse
    {
        $peer = PeerRequest::find($id);
        if ($peer === null || !$peer->secretMatches((string) $request->header('X-Peer-Secret'))) {
            return response()->json(['error' => 'not_found', 'message' => 'Unknown request.'], 404);
        }

        if ($peer->expired()) {
            return response()->json(['status' => 'expired']);
        }

        if ($peer->status === PeerRequest::APPROVED) {
            if ($peer->token === null) {
                return response()->json(['status' => 'approved', 'token' => null, 'message' => 'The token was handed out already.']);
            }

            $token = $peer->token;
            $peer->update(['token' => null]);

            return response()->json(['status' => 'approved', 'token' => $token]);
        }

        return response()->json(['status' => $peer->status]);
    }

    public function index(): JsonResponse
    {
        return response()->json(['data' => PeerRequest::pending()->get()->map(fn (PeerRequest $p) => $this->item($p))->values()]);
    }

    public function approve(string $id): JsonResponse
    {
        $peer = PeerRequest::pending()->findOrFail($id);
        $peer->approve();

        return response()->json(['data' => $this->item($peer->refresh())]);
    }

    public function deny(string $id): JsonResponse
    {
        $peer = PeerRequest::pending()->findOrFail($id);
        $peer->deny();

        return response()->json(['data' => $this->item($peer->refresh())]);
    }

    /** @return array{id: string, name: string, status: string, requested_ip: ?string, created_at: ?string} */
    private function item(PeerRequest $peer): array
    {
        return ['id' => $peer->id, 'name' => $peer->name, 'status' => $peer->status, 'requested_ip' => $peer->requested_ip, 'created_at' => $peer->created_at?->toIso8601String()];
    }
}
