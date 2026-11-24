<?php

namespace App\Http\Controllers\Api;

use App\Domain\Artwork\NowPlayingArtwork;
use App\Domain\CdPlayer\CdPlayers;
use App\Domain\Storage\StreamUrl;
use App\Http\Controllers\Api\Concerns\GuardsDeviceAccess;
use App\Http\Controllers\Controller;
use App\Integrations\Contracts\PlayStreamUrlInterface;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The CD player on a ReMoment Node as a stream source: the node plays the disc in its drive to Icecast and a speaker with
 * `stream_url` plays that URL. See docs/architecture/node-ripper.md, "CD player".
 */
class CdPlayerController extends Controller
{
    use GuardsDeviceAccess;

    /** The CD players (one per node that can play its disc), the disc as of the last check, what they do now and who plays them. */
    public function index(): JsonResponse
    {
        $icecast = new \App\Domain\Radio\Relay\IcecastStatus;

        return response()->json(['data' => CdPlayers::nodes()->map(fn ($n) => CdPlayers::describe($n, $icecast))->all()]);
    }

    /** Play a node's disc on a device (capability `stream_url`) from `track` (default the first); `node_id` may be left out while there is only one. */
    public function play(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate(['node_id' => ['nullable', 'integer'], 'track' => ['nullable', 'integer', 'min:1', 'max:99']]);
        $nodes = CdPlayers::nodes();

        if ($nodes->isEmpty()) {
            return response()->json(['error' => 'unsupported', 'message' => 'No node has a CD drive that can play switched on.'], 422);
        }

        $node = isset($data['node_id']) ? $nodes->firstWhere('id', $data['node_id']) : ($nodes->count() === 1 ? $nodes->first() : null);

        if ($node === null) {
            return response()->json(['error' => 'invalid', 'message' => isset($data['node_id']) ? 'That node cannot play a CD.' : 'More than one CD player: give node_id.'], 422);
        }

        $track = $data['track'] ?? null;

        return $this->withDriver($device, PlayStreamUrlInterface::class, 'stream_url', function (PlayStreamUrlInterface $driver) use ($device, $node, $track) {
            if (!CdPlayers::online($node)) {
                return response()->json(['error' => 'node_offline', 'message' => CdPlayers::label($node).' is offline.'], 503);
            }

            if (!CdPlayers::ensureLive($node, $track)) {
                return response()->json(['error' => 'cd_not_live', 'message' => 'The disc did not start in time. Is there an audio CD in the drive, and is Icecast up?'], 502);
            }

            $logo = ($proxy = NowPlayingArtwork::logo('cd')['proxy_320'] ?? null) ? StreamUrl::storage($proxy) : null;
            $driver->playStreamUrl(CdPlayers::url($node), CdPlayers::title($node, $track), $logo);
            CdPlayers::addTarget($node, $device->id);

            return ['status' => 'ok', 'url' => CdPlayers::url($node), 'node_id' => $node->id, 'title' => CdPlayers::title($node, $track), 'track' => $track];
        });
    }
}
