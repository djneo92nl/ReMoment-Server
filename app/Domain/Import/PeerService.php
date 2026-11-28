<?php

namespace App\Domain\Import;

use App\Models\Peer;

/** Adding another ReMoment server as an import source through the approval handshake (docs/api/peer-requests.md). */
class PeerService
{
    /**
     * Asks the server at $url for access. The other server's admin approves in its web UI; `refresh()` collects the token.
     *
     * @throws \InvalidArgumentException the server cannot be used (not ReMoment, itself, no library, incompatible)
     */
    public function connect(string $url, string $asName): Peer
    {
        $url = rtrim(trim($url), '/');
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://'.$url;
        }

        $client = new PeerClient($url);
        try {
            $info = $client->info();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('That address did not answer as a ReMoment server: '.$e->getMessage());
        }

        $serverId = $info['server_id'] ?? null;
        if (!is_string($serverId) || $serverId === '') {
            throw new \InvalidArgumentException('That server is too old to import from (no server_id in /api/info).');
        }
        if ($serverId === ServerIdentity::id()) {
            throw new \InvalidArgumentException('That is this server itself.');
        }
        if (($info['api_version'] ?? null) !== \App\Http\Controllers\Api\InfoController::API_VERSION) {
            throw new \InvalidArgumentException('That server speaks another API version: upgrade the older one.');
        }
        if (!in_array($info['features']['profile'] ?? 'standard', ['standard', 'full'], true)) {
            throw new \InvalidArgumentException('That server has no library (its profile is Control).');
        }

        $peer = Peer::firstOrNew(['server_id' => $serverId]);
        if ($peer->exists && $peer->status === Peer::ACTIVE) {
            return $peer;
        }

        $request = $client->requestAccess('ReMoment import from '.config('app.name'));
        $peer->fill([
            'name' => (string) ($info['name'] ?? $url), 'url' => $url, 'status' => Peer::PENDING,
            'request_id' => $request['id'], 'secret' => $request['secret'], 'token' => null,
        ])->save();

        return $peer;
    }

    /** Polls a pending handshake; an approval stores the token. @return string the peer's status afterwards */
    public function refresh(Peer $peer): string
    {
        if ($peer->status !== Peer::PENDING) {
            return $peer->status;
        }

        $answer = (new PeerClient($peer->url))->poll((string) $peer->request_id, (string) $peer->secret);

        match ($answer['status'] ?? null) {
            'approved' => $peer->update(['status' => Peer::ACTIVE, 'token' => $answer['token'] ?? null, 'secret' => null, 'request_id' => null, 'last_seen_at' => now()]),
            'denied' => $peer->update(['status' => Peer::DENIED, 'secret' => null]),
            'expired' => $peer->update(['status' => Peer::EXPIRED, 'secret' => null]),
            default => null,
        };

        // An approved answer without a token (collected earlier) cannot be used: ask again.
        if ($peer->status === Peer::ACTIVE && $peer->token === null) {
            $peer->update(['status' => Peer::EXPIRED]);
        }

        return $peer->status;
    }
}
