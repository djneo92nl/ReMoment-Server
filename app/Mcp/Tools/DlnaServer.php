<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use App\Mcp\Tools\Concerns\RequiresAdmin;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('ADMIN (needs the admin token; standard or full profile). ReMoment as a DLNA MediaServer (docs/architecture/dlna-server.md). Call with no arguments to read the settings; give enabled (off by default: anything on the network can browse the local files once on) and/or name (what clients show) to change them. Goes through the admin REST API.')]
class DlnaServer extends Tool
{
    use CallsApi;
    use RequiresAdmin;

    public function schema(JsonSchema $schema): array
    {
        return [
            'enabled' => $schema->boolean()->description('Serve the local library to DLNA clients'),
            'name' => $schema->string()->description('Server name shown by clients; empty = ReMoment')->max(60),
        ];
    }

    public function handle(Request $request): Response
    {
        if ($denied = $this->adminDenied()) {
            return $denied;
        }

        $data = $request->validate(['enabled' => 'nullable|boolean', 'name' => 'nullable|string|max:60']);
        $changes = $this->filled($data);

        return $changes === [] ? $this->api('GET', 'admin/dlna-server') : $this->api('PUT', 'admin/dlna-server', $changes);
    }
}
