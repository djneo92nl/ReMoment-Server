<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\CallsApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('The server\'s own AI provider (docs/api/ai.md), when the admin set one up. actions: status (enabled, whether names are shared, daily limit and use), create_playlist (prompt; kind playlist|mood; method rules = a smart playlist, pick = the AI picks tracks by name, only when names are shared; limit), play (device_id, and what create_playlist takes: replaces that speaker\'s queue and starts it, saves no playlist), analyse_listening (days; refresh=true asks again instead of today\'s answer). Each create, play or new analysis counts against the household\'s daily limit and may cost money: you can usually do the same yourself for free with manage_playlist set_rules, listening_stats and listening_insights.')]
class AiAssistant extends Tool
{
    use CallsApi;

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['status', 'create_playlist', 'play', 'analyse_listening'])->required(),
            'device_id' => $schema->integer()->description('play: the speaker'),
            'prompt' => $schema->string()->max(500)->description('create_playlist, play: what you want to hear, in any language'),
            'kind' => $schema->string()->enum(['playlist', 'mood'])->description('create_playlist, play'),
            'method' => $schema->string()->enum(['rules', 'pick'])->description('create_playlist, play; default rules'),
            'limit' => $schema->integer()->min(1)->max(500)->description('create_playlist, play: the most tracks'),
            'days' => $schema->integer()->min(1)->max(365)->description('analyse_listening: window ending today, default 90'),
            'scope' => $schema->string()->description('analyse_listening: local, streaming, all or a library id'),
            'refresh' => $schema->boolean()->description('analyse_listening'),
        ];
    }

    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'action' => 'required|in:status,create_playlist,play,analyse_listening', 'device_id' => 'required_if:action,play|nullable|integer',
            'prompt' => 'nullable|string|max:500', 'kind' => 'nullable|in:playlist,mood', 'method' => 'nullable|in:rules,pick', 'limit' => 'nullable|integer|min:1|max:500',
            'days' => 'nullable|integer|min:1|max:365', 'scope' => 'nullable|string|max:50', 'refresh' => 'nullable|boolean',
        ]);
        $only = fn (string ...$keys) => $this->filled(array_intersect_key($data, array_flip($keys)));

        return match ($data['action']) {
            'status' => $this->api('GET', 'library/ai'),
            'create_playlist' => $this->api('POST', 'library/ai/playlists', $only('prompt', 'kind', 'method', 'limit')),
            'play' => $this->api('POST', "devices/{$data['device_id']}/library/play-ai", $only('prompt', 'kind', 'method', 'limit')),
            'analyse_listening' => $this->api('POST', 'library/ai/analysis', $only('days', 'scope', 'refresh')),
        };
    }
}
