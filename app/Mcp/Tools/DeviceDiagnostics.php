<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Health and technical state of devices (docs/api/devices-technical.md). action: health (the whole fleet: counts, problems, one ok flag), status (device_id: state, listener, uptime, drops, latency, problem), events (device_id; optional kinds comma separated, since, limit, cursor: the timeline), capabilities (device_id: each capability with whether the device has it and why). With the admin token also: diagnostics (device_id: meta, cache, ports, address history, lint), diagnose (device_id: the "why is it offline" ladder), restart_listener, refresh (re-read sources, clear cached values), rediscover (find the device again by its identifiers and update its address). Goes through the REST API.')]
class DeviceDiagnostics extends Tool
{
    use CallsApi;

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['health', 'status', 'events', 'capabilities', 'diagnostics', 'diagnose', 'restart_listener', 'refresh', 'rediscover'])->required(),
            'device_id' => $schema->integer()->description('every action but health'),
            'kinds' => $schema->string()->description('events: comma separated, of state, listener, listener_error, ip_change, stale, command, alert'),
            'since' => $schema->string()->description('events: a date or ISO time'),
            'limit' => $schema->integer()->description('events: 1-200'),
            'cursor' => $schema->integer()->description('events: next_cursor of the previous page'),
        ];
    }

    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'action' => 'required|in:health,status,events,capabilities,diagnostics,diagnose,restart_listener,refresh,rediscover',
            'device_id' => 'nullable|integer', 'kinds' => 'nullable|string', 'since' => 'nullable|string', 'limit' => 'nullable|integer', 'cursor' => 'nullable|integer',
        ]);

        if ($data['action'] !== 'health' && !isset($data['device_id'])) {
            return Response::error("invalid (422): {$data['action']} needs device_id.");
        }
        $id = $data['device_id'] ?? 0;

        return match ($data['action']) {
            'health' => $this->api('GET', 'devices/health'),
            'status' => $this->api('GET', "devices/{$id}/status"),
            'events' => $this->api('GET', "devices/{$id}/events", $this->filled(['kinds' => $data['kinds'] ?? null, 'since' => $data['since'] ?? null, 'limit' => $data['limit'] ?? null, 'cursor' => $data['cursor'] ?? null])),
            'capabilities' => $this->api('GET', "devices/{$id}/capabilities"),
            'diagnostics' => $this->api('GET', "admin/devices/{$id}/diagnostics"),
            'diagnose' => $this->api('POST', "admin/devices/{$id}/diagnose"),
            'restart_listener' => $this->api('POST', "admin/devices/{$id}/listener/restart"),
            'refresh' => $this->api('POST', "admin/devices/{$id}/refresh"),
            'rediscover' => $this->api('POST', "admin/devices/{$id}/rediscover"),
        };
    }
}
