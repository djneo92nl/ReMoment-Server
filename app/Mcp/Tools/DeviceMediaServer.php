<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use App\Mcp\Tools\Concerns\RequiresAdmin;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('ADMIN (needs the admin token). The DLNA server a B&O speaker (BeoSound Moment) builds its own library from (capability device_media_server). action list (default): the servers the speaker found, which is selected, whether it is scanning, and which one is this ReMoment (this_server). select: make `server` the one the speaker uses (it deselects the others and starts a full scan, which can take minutes). harvest: have the selected server read again. Goes through the admin REST API; see docs/api/device-settings.md.')]
class DeviceMediaServer extends Tool
{
    use CallsApi;
    use RequiresAdmin;

    public function schema(JsonSchema $schema): array
    {
        return [
            'device_id' => $schema->integer()->required(),
            'action' => $schema->string()->enum(['list', 'select', 'harvest'])->description('Default list'),
            'server' => $schema->string()->description('The server id from list (its uuid); needed for select and harvest'),
        ];
    }

    public function handle(Request $request): Response
    {
        if ($denied = $this->adminDenied()) {
            return $denied;
        }

        $data = $request->validate(['device_id' => 'required|integer', 'action' => 'nullable|in:list,select,harvest', 'server' => 'nullable|string|regex:/^[A-Za-z0-9-]+$/']);
        $path = 'devices/'.$data['device_id'].'/media-servers';
        $action = $data['action'] ?? 'list';

        if ($action !== 'list' && empty($data['server'])) {
            return Response::error('invalid (422): '.$action.' needs a server.');
        }

        return match ($action) {
            'select' => $this->api('PUT', $path.'/'.$data['server'], ['selected' => true]),
            'harvest' => $this->api('POST', $path.'/'.$data['server'].'/harvest'),
            default => $this->api('GET', $path),
        };
    }
}
