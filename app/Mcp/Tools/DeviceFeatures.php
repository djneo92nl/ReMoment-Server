<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Everything a device can do or tell, in one catalogue (docs/api/device-features.md): the standard operations of its driver contracts (key std.*) and the features the device describes about itself, a manifest declares or the household added (ase.*, upnp.*, wiim.*, custom.*). One tool instead of one per feature. action: list (device_id; optional group: each feature with kind, parameters, risk, verified, supported and why not), read (device_id, key: the current value, asked from the device), invoke (device_id, key, params: for a toggle, number, select or text feature {"value": ...}). A feature with risk `dangerous` needs the admin token; `verified: untested` means nobody tried it on real hardware. With the admin token also: scan (read what the device says about itself, GET only), console (device_id, path, optional port: one GET to the device), make_custom (device_id, label, kind, read {path, pointer}, optional request, group, scope device|model). Goes through the REST API.')]
class DeviceFeatures extends Tool
{
    use CallsApi;

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'read', 'invoke', 'scan', 'console', 'make_custom'])->required(),
            'device_id' => $schema->integer()->required(),
            'group' => $schema->string()->description('list: only this group'),
            'key' => $schema->string()->description('read, invoke: the feature key from list'),
            'params' => $schema->object()->description('invoke: the parameters of the feature (see its `params`)'),
            'path' => $schema->string()->description('console: starts with /'),
            'port' => $schema->integer()->description('console: one of the device\'s ports'),
            'label' => $schema->string()->description('make_custom'),
            'kind' => $schema->string()->description('make_custom: readonly, toggle, number, select, text, button or action'),
            'read' => $schema->object()->description('make_custom: {path, pointer?, port?, scheme?}'),
            'request' => $schema->object()->description('make_custom: {method, path, body?, query?}, placeholders {param}'),
            'scope' => $schema->string()->enum(['device', 'model'])->description('make_custom: this device, or every device of its model'),
            'group_name' => $schema->string()->description('make_custom: the group the feature is listed under'),
        ];
    }

    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'action' => 'required|in:list,read,invoke,scan,console,make_custom', 'device_id' => 'required|integer',
            'group' => 'nullable|string', 'key' => 'nullable|string', 'params' => 'nullable|array', 'path' => 'nullable|string', 'port' => 'nullable|integer',
            'label' => 'nullable|string', 'kind' => 'nullable|string', 'read' => 'nullable|array', 'request' => 'nullable|array', 'scope' => 'nullable|in:device,model', 'group_name' => 'nullable|string',
        ]);
        $id = $data['device_id'];

        $needs = ['read' => 'key', 'invoke' => 'key', 'console' => 'path', 'make_custom' => 'label'][$data['action']] ?? null;
        if ($needs !== null && empty($data[$needs])) {
            return Response::error("invalid (422): {$data['action']} needs {$needs}.");
        }

        return match ($data['action']) {
            'list' => $this->api('GET', "devices/{$id}/features", $this->filled(['group' => $data['group'] ?? null])),
            'read' => $this->api('GET', "devices/{$id}/features/{$data['key']}/value"),
            'invoke' => $this->api('POST', "devices/{$id}/features/{$data['key']}", ['params' => (object) ($data['params'] ?? [])]),
            'scan' => $this->api('POST', "admin/devices/{$id}/features/scan"),
            'console' => $this->api('POST', "admin/devices/{$id}/console", $this->filled(['path' => $data['path'], 'port' => $data['port'] ?? null])),
            'make_custom' => $this->api('POST', "admin/devices/{$id}/features/custom", $this->filled([
                'label' => $data['label'], 'kind' => $data['kind'] ?? null, 'read' => $data['read'] ?? null, 'request' => $data['request'] ?? null,
                'scope' => $data['scope'] ?? null, 'group' => $data['group_name'] ?? null,
            ])),
        };
    }
}
