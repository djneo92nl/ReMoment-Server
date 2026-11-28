<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Rooms: named places in the house, one room per device (docs/api/rooms.md). Open. action: list, create (name; optional icon, max_volume, device_ids), update (id; any of name, icon, max_volume, no_max_volume, sort_order, device_ids: the room then holds exactly these devices), delete (id; its devices become roomless), volume (id, volume 0-100: every device of the room, each held to its limits), pause (id: every device of the room). A room max_volume caps every device in it. Devices answer with their `room` in list_devices / get_device.')]
class Rooms extends Tool
{
    use CallsApi;

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'create', 'update', 'delete', 'volume', 'pause'])->required(),
            'id' => $schema->integer()->description('update, delete, volume, pause'),
            'name' => $schema->string()->description('create, update'),
            'icon' => $schema->string()->description('create, update: a lowercase icon key such as "bed" or "kitchen-set"'),
            'max_volume' => $schema->integer()->description('create, update: 0-100, no device in the room goes above it'),
            'no_max_volume' => $schema->boolean()->description('update: remove the maximum volume'),
            'sort_order' => $schema->integer()->description('update'),
            'device_ids' => $schema->array()->items($schema->integer())->description('create, update: replaces the room\'s devices'),
            'volume' => $schema->integer()->description('volume: 0-100'),
        ];
    }

    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'action' => 'required|in:list,create,update,delete,volume,pause',
            'id' => 'nullable|integer', 'name' => 'nullable|string', 'icon' => 'nullable|string',
            'max_volume' => 'nullable|integer', 'no_max_volume' => 'nullable|boolean', 'sort_order' => 'nullable|integer',
            'device_ids' => 'nullable|array', 'device_ids.*' => 'integer', 'volume' => 'nullable|integer',
        ]);

        if (in_array($data['action'], ['update', 'delete', 'volume', 'pause'], true) && !isset($data['id'])) {
            return Response::error("invalid (422): {$data['action']} needs id.");
        }

        $body = $this->filled([
            'name' => $data['name'] ?? null, 'icon' => $data['icon'] ?? null, 'max_volume' => $data['max_volume'] ?? null,
            'sort_order' => $data['sort_order'] ?? null, 'device_ids' => $data['device_ids'] ?? null,
        ]);
        if (!empty($data['no_max_volume']) && $data['action'] === 'update') {
            $body['max_volume'] = null;
        }

        return match ($data['action']) {
            'create' => $this->api('POST', 'rooms', $body),
            'update' => $this->api('PUT', "rooms/{$data['id']}", $body),
            'delete' => $this->api('DELETE', "rooms/{$data['id']}"),
            'volume' => $this->api('PUT', "rooms/{$data['id']}/volume", ['volume' => $data['volume'] ?? null]),
            'pause' => $this->api('POST', "rooms/{$data['id']}/pause"),
            default => $this->api('GET', 'rooms'),
        };
    }
}
