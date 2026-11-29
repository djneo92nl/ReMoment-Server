<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use App\Mcp\Tools\Concerns\RequiresAdmin;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('ADMIN (needs the admin token). Copy the tracks of a DLNA server into the local library (docs/api/import.md). Steps: `plan` (server_id, optional root folder, album text, limit, allow_transcodes) is the pre-flight: counts, bytes, free space on the library, skips with reasons (no_resource, transcode_only, not_audio, already_local, over_limit); it moves nothing. `start` (same fields) queues one download per track (202, a batch id) and refuses when the planned bytes do not fit. `status` (batch) shows counts per status (queued, running, done, skipped, failed, cancelled) and the items; `list` shows recent batches; `cancel` (batch) stops what is still queued. `export_manifest` shows what THIS server would export to a peer (format, server id, counts, model versions). `peers` lists the ReMoment servers this one imports from; `add_peer` (url) asks one for access (its admin approves, then `refresh_peer` collects the token); `plan_peer` / `import_peer` (peer_id, optional artist, album, limit, all, owner_id) plan and start an import from it (files plus analysis and metadata; poll with `status`); `remove_peer`. `peer_requests` lists other ReMoment servers waiting for approval to import from this one; `approve_peer` / `deny_peer` (id) decides (approving signs that server in like an app: only approve one the owner recognises; docs/api/peer-requests.md). The DLNA source stays linked to the imported file. Goes through the admin REST API, so its answers and errors are the same.')]
class ImportLibrary extends Tool
{
    use CallsApi;
    use RequiresAdmin;

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['plan', 'start', 'status', 'list', 'cancel', 'export_manifest', 'peer_requests', 'approve_peer', 'deny_peer', 'peers', 'add_peer', 'refresh_peer', 'plan_peer', 'import_peer', 'remove_peer'])->required(),
            'server_id' => $schema->integer()->description('plan/start: the DLNA server (its id, from the DLNA settings or the library sources)'),
            'root' => $schema->string()->description('plan/start: a folder to start in (title, object id or a path like Muziek/Albums)'),
            'album' => $schema->string()->description('plan/start: only tracks whose album name contains this text'),
            'limit' => $schema->integer()->description('plan/start: at most this many tracks'),
            'allow_transcodes' => $schema->boolean()->description('plan/start: accept tracks the server only offers as its own transcode (default: the server setting, on)'),
            'batch' => $schema->string()->description('status/cancel: the batch id returned by start'),
            'id' => $schema->string()->description('approve_peer/deny_peer: the id of the request (from peer_requests)'),
            'url' => $schema->string()->description('add_peer: address of the other ReMoment server'),
            'peer_id' => $schema->integer()->description('refresh_peer/plan_peer/import_peer/remove_peer: the peer (from peers)'),
            'artist' => $schema->string()->description('plan_peer/import_peer: only tracks whose artist contains this text'),
            'all' => $schema->boolean()->description('plan_peer/import_peer: ignore the cursor of an earlier import'),
            'owner_id' => $schema->integer()->description('plan_peer/import_peer: the profile whose library gets the tracks'),
        ];
    }

    public function handle(Request $request): Response
    {
        if ($denied = $this->adminDenied()) {
            return $denied;
        }

        $data = $request->validate([
            'action' => 'required|in:plan,start,status,list,cancel,export_manifest,peer_requests,approve_peer,deny_peer,peers,add_peer,refresh_peer,plan_peer,import_peer,remove_peer',
            'server_id' => 'nullable|integer', 'root' => 'nullable|string', 'album' => 'nullable|string',
            'limit' => 'nullable|integer', 'allow_transcodes' => 'nullable|boolean', 'batch' => 'nullable|string', 'id' => 'nullable|string',
            'url' => 'nullable|string', 'peer_id' => 'nullable|integer', 'artist' => 'nullable|string', 'all' => 'nullable|boolean', 'owner_id' => 'nullable|integer',
        ]);

        $need = fn (string $field) => Response::error("invalid (422): {$field} is required.");
        $body = array_filter(collect($data)->only(['server_id', 'root', 'album', 'limit', 'allow_transcodes'])->all(), fn ($v) => $v !== null);
        $peerBody = array_filter(collect($data)->only(['artist', 'album', 'limit', 'all', 'owner_id'])->all(), fn ($v) => $v !== null);
        $peer = isset($data['peer_id']) ? 'admin/peers/'.$data['peer_id'] : null;

        return match ($data['action']) {
            'plan' => isset($data['server_id']) ? $this->api('POST', 'admin/import/dlna/plan', $body) : $need('server_id'),
            'start' => isset($data['server_id']) ? $this->api('POST', 'admin/import/dlna', $body) : $need('server_id'),
            'list' => $this->api('GET', 'admin/import/batches'),
            'peers' => $this->api('GET', 'admin/peers'),
            'add_peer' => isset($data['url']) ? $this->api('POST', 'admin/peers', ['url' => $data['url']]) : $need('url'),
            'refresh_peer' => $peer ? $this->api('POST', $peer.'/refresh') : $need('peer_id'),
            'plan_peer' => $peer ? $this->api('POST', $peer.'/plan', $peerBody) : $need('peer_id'),
            'import_peer' => $peer ? $this->api('POST', $peer.'/import', $peerBody) : $need('peer_id'),
            'remove_peer' => $peer ? $this->api('DELETE', $peer) : $need('peer_id'),
            'export_manifest' => $this->api('GET', 'admin/library-export/manifest'),
            'peer_requests' => $this->api('GET', 'admin/peer-requests'),
            'approve_peer' => isset($data['id']) ? $this->api('POST', 'admin/peer-requests/'.$data['id'].'/approve') : $need('id'),
            'deny_peer' => isset($data['id']) ? $this->api('POST', 'admin/peer-requests/'.$data['id'].'/deny') : $need('id'),
            'status' => isset($data['batch']) ? $this->api('GET', 'admin/import/batches/'.$data['batch']) : $need('batch'),
            'cancel' => isset($data['batch']) ? $this->api('DELETE', 'admin/import/batches/'.$data['batch']) : $need('batch'),
        };
    }
}
