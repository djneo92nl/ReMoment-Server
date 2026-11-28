<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use App\Models\AdminToken;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Library owners ("profiles", docs/api/owners.md): whose library, playlists and history these are. Not accounts: no registration, no roles, never admin rights. `list` is open (id, name, slug, protected = has a PIN, house, exposed). The rest is ADMIN (needs the admin token): `create` (name, optional pin of 4 to 8 digits), `update` (id: name, pin, clear_pin, exposed), `delete` (id; the House owner cannot be deleted; the tracks of a deleted profile go to House). Library membership: `track_owners` (track_id: who has the track in their library), `add_to_library` / `remove_from_library` (track_id) act as the owner of this connection (send X-Owner or an owner token; a guest gets 401 owner_required): removing the last owner’s link deletes the track’s files. Which owner a client acts as is chosen by the client (X-Owner header, owner token, web cookie), not by this tool.')]
class Owners extends Tool
{
    use CallsApi;

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'create', 'update', 'delete', 'track_owners', 'add_to_library', 'remove_from_library'])->required(),
            'id' => $schema->integer()->description('update/delete: the owner id'),
            'track_id' => $schema->integer()->description('track_owners / add_to_library / remove_from_library'),
            'name' => $schema->string()->max(60),
            'pin' => $schema->string()->description('create/update: 4 to 8 digits'),
            'clear_pin' => $schema->boolean()->description('update: remove the PIN'),
            'exposed' => $schema->boolean()->description('update: visible to other servers'),
        ];
    }

    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'action' => 'required|in:list,create,update,delete,track_owners,add_to_library,remove_from_library', 'id' => 'nullable|integer', 'track_id' => 'nullable|integer', 'name' => 'nullable|string|max:60',
            'pin' => 'nullable|string|max:20', 'clear_pin' => 'nullable|boolean', 'exposed' => 'nullable|boolean',
        ]);

        $need = fn (string $field) => Response::error("invalid (422): {$field} is required.");
        $body = array_filter(collect($data)->only(['name', 'pin', 'clear_pin', 'exposed'])->all(), fn ($v) => $v !== null);

        if ($data['action'] === 'list') {
            return $this->api('GET', 'owners');
        }

        if (in_array($data['action'], ['track_owners', 'add_to_library', 'remove_from_library'], true)) {
            if (!isset($data['track_id'])) {
                return $need('track_id');
            }

            return match ($data['action']) {
                'track_owners' => $this->api('GET', "library/tracks/{$data['track_id']}/owners"),
                'add_to_library' => $this->api('POST', "library/tracks/{$data['track_id']}/ownership"),
                'remove_from_library' => $this->api('DELETE', "library/tracks/{$data['track_id']}/ownership"),
            };
        }

        // Everything but `list` goes to the admin routes: without the admin token it is refused here, as the bridge would.
        $plain = request()->bearerToken();
        if (!$plain || AdminToken::findPlain($plain) === null) {
            return Response::error('unauthenticated (401): A valid admin token is required (Authorization: Bearer rmt_… from POST /api/admin/login).');
        }

        return match ($data['action']) {
            'create' => isset($data['name']) ? $this->api('POST', 'admin/owners', $body) : $need('name'),
            'update' => isset($data['id']) ? $this->api('PUT', 'admin/owners/'.$data['id'], $body) : $need('id'),
            'delete' => isset($data['id']) ? $this->api('DELETE', 'admin/owners/'.$data['id']) : $need('id'),
        };
    }
}
