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

    /**
     * A read-only JSON answer of another server of the account (`/peer/{id}/{path}`), null when it does not answer.
     *
     * @return array<string, mixed>|null
     */
    public function peerJson(int|string $peer, string $path, array $query = []): ?array
    {
        try {
            $res = $this->http()->get('/peer/'.$peer.'/'.ltrim($path, '/'), $query);
        } catch (ConnectionException) {
            return null;
        }

        return $res->ok() && is_array($res->json()) ? $res->json() : null;
    }

    /** Where this server reads another server's audio from (the agent's local door); never hand it to a device. */
    public function peerStreamUrl(int|string $peer, int|string $track): string
    {
        return rtrim((string) config('cloud.agent_url'), '/').'/peer/'.(int) $peer.'/stream/'.(int) $track;
    }

    /** The file extension of a remote track, from the type its stream answers with (the browse lists do not carry it). */
    public function peerExtension(int|string $peer, int|string $track): ?string
    {
        try {
            $res = Http::timeout(15)->withHeaders(['Range' => 'bytes=0-0'])->get($this->peerStreamUrl($peer, $track));
        } catch (ConnectionException) {
            return null;
        }

        $type = strtolower(trim(explode(';', (string) $res->header('Content-Type'))[0]));

        return $res->successful() ? (self::EXTENSIONS[$type] ?? null) : null;
    }

    private const EXTENSIONS = [
        'audio/flac' => 'flac', 'audio/x-flac' => 'flac', 'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3',
        'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/ogg' => 'ogg', 'audio/opus' => 'opus',
        'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/wave' => 'wav',
    ];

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
