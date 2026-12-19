<?php

namespace App\Domain\Cloud;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The local door of the ReMoment Cloud agent (relay/internal/agent/manager.go in the cloud repo): is this server connected
 * to a cloud account, connect it with a one-time pairing code, disconnect it, and which other servers the account has.
 * The agent runs the connection; this class never talks to the cloud itself. See docs/architecture/cloud.md.
 */
class CloudAgent
{
    /** One line for the settings index. */
    public static function summary(): string
    {
        if (!config('cloud.agent_url')) {
            return 'Not set up';
        }

        $status = (new self)->status(2);

        return match (true) {
            $status === null => 'Agent not running',
            !$status['paired'] => 'Not connected',
            $status['connected'] => 'Connected',
            default => 'Connecting…',
        };
    }

    /** @return array{paired: bool, connected: bool, cloud: ?string, remote_id: ?string, last_error: ?string}|null null while the agent is not running */
    public function status(int $timeout = 5): ?array
    {
        try {
            $res = $this->http($timeout)->get('/status');
        } catch (ConnectionException) {
            return null;
        }

        if (!$res->ok()) {
            return null;
        }

        return [
            'paired' => (bool) $res->json('paired'),
            'connected' => (bool) $res->json('connected'),
            'cloud' => $res->json('cloud'),
            'remote_id' => $res->json('remote_id'),
            'last_error' => $res->json('last_error') ?: null,
        ];
    }

    /** @throws CloudAgentException with what to tell the admin */
    public function pair(string $cloud, string $code): void
    {
        $this->control('/pair', ['cloud' => $cloud, 'code' => $code]);
    }

    /** @throws CloudAgentException */
    public function unpair(): void
    {
        $this->control('/unpair', []);
    }

    /**
     * The account's other online servers, [{id, name}]; empty when not connected or the cloud does not answer.
     *
     * @return list<array{id: int|string, name: string}>
     */
    public function peers(): array
    {
        try {
            $res = $this->http()->get('/peers');
        } catch (ConnectionException) {
            return [];
        }

        return $res->ok() ? array_values(array_filter((array) $res->json(), 'is_array')) : [];
    }

    private function control(string $path, array $body): void
    {
        try {
            // JSON body plus this header: the agent refuses anything a web page in a browser could have sent.
            $res = $this->http()->withHeaders(['X-Remoment-Control' => '1'])->asJson()->post($path, $body);
        } catch (ConnectionException) {
            throw new CloudAgentException('The cloud agent is not running next to this server. Start it first (see below).');
        }

        if (!$res->successful()) {
            throw new CloudAgentException((string) ($res->json('error') ?: 'The cloud agent refused the request ('.$res->status().').'));
        }
    }

    private function http(int $timeout = 20): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('cloud.agent_url'), '/'))->timeout($timeout)->acceptJson();
    }
}
