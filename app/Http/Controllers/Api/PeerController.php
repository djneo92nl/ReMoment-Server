<?php

namespace App\Http\Controllers\Api;

use App\Domain\Import\PeerImporter;
use App\Domain\Import\PeerService;
use App\Http\Controllers\Controller;
use App\Models\Peer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Other ReMoment servers as an import source (docs/api/import.md), admin token only; the handshake is docs/api/peer-requests.md. */
class PeerController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Peer::orderBy('name')->get()->map(fn (Peer $p) => $this->item($p))->values()]);
    }

    /** Asks the server at `url` for access; its admin approves, then `refresh` collects the token. */
    public function store(Request $request, PeerService $peers): JsonResponse
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:255']]);

        try {
            $peer = $peers->connect($data['url'], (string) config('app.name'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'invalid_peer', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->item($peer)], $peer->wasRecentlyCreated || $peer->status === Peer::PENDING ? 202 : 200);
    }

    public function refresh(Peer $peer, PeerService $peers): JsonResponse
    {
        try {
            $peers->refresh($peer);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'peer_unreachable', 'message' => $e->getMessage()], 502);
        }

        return response()->json(['data' => $this->item($peer->refresh())]);
    }

    public function destroy(Peer $peer): JsonResponse
    {
        $peer->delete();

        return response()->json(['status' => 'ok']);
    }

    /** Pre-flight against the other server: what would be downloaded, what is already here, the size and the room. */
    public function plan(Request $request, Peer $peer, PeerImporter $importer): JsonResponse
    {
        try {
            $plan = $importer->plan($peer, $this->options($request));
        } catch (\Throwable $e) {
            return response()->json(['error' => 'peer_unreachable', 'message' => $e->getMessage()], 502);
        }

        $plan['sample'] = array_map(fn ($i) => ['title' => $i['title'], 'filename' => $i['filename'], 'bytes' => $i['bytes'], 'mapped' => $i['item']['local_file_id'] !== null], array_slice($plan['items'], 0, 10));
        $plan['skips'] = array_slice($plan['skipped_items'], 0, 50);
        unset($plan['items'], $plan['skipped_items']);

        return response()->json(['data' => $plan]);
    }

    public function import(Request $request, Peer $peer, PeerImporter $importer): JsonResponse
    {
        try {
            $result = $importer->start($peer, $this->options($request));
        } catch (\RuntimeException $e) {
            return response()->json(['error' => 'cannot_import', 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'peer_unreachable', 'message' => $e->getMessage()], 502);
        }

        return response()->json(['data' => ['batch' => $result['batch'], 'queued' => $result['queued'], 'skipped' => $result['skipped']]], 202);
    }

    private function options(Request $request): array
    {
        $data = $request->validate([
            'artist' => ['nullable', 'string', 'max:255'], 'album' => ['nullable', 'string', 'max:255'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'all' => ['nullable', 'boolean'], 'owner_id' => ['nullable', 'integer', 'exists:library_owners,id'],
        ]);

        return array_filter($data, fn ($v) => $v !== null);
    }

    /** @return array{id: int, name: string, url: string, server_id: string, status: string, last_cursor: int, last_seen_at: ?string} */
    private function item(Peer $peer): array
    {
        return ['id' => $peer->id, 'name' => $peer->name, 'url' => $peer->url, 'server_id' => $peer->server_id, 'status' => $peer->status, 'last_cursor' => (int) $peer->last_cursor, 'last_seen_at' => $peer->last_seen_at?->toIso8601String()];
    }
}
