<?php

namespace App\Services;

use App\Domain\Credentials\ServiceCredentials;
use App\Models\Setting;

class LastfmSessionService
{
    public function getAuthorizationUrl(): string
    {
        return 'https://www.last.fm/api/auth/?'.http_build_query([
            'api_key' => ServiceCredentials::value('lastfm', 'api_key'),
            'cb' => route('lastfm.callback'),
        ]);
    }

    public function handleCallback(string $token): void
    {
        $response = $this->signedRequest([
            'method' => 'auth.getsession',
            'token' => $token,
        ]);

        $sessionKey = $response['session']['key'] ?? null;

        if (!$sessionKey) {
            throw new \RuntimeException('Last.fm did not return a session key.');
        }

        Setting::set('lastfm_session_key', $sessionKey);
        Setting::set('lastfm_username', $response['session']['name'] ?? '');
    }

    public function isConnected(): bool
    {
        return Setting::get('lastfm_session_key') !== null;
    }

    public function username(): ?string
    {
        return Setting::get('lastfm_username');
    }

    public function disconnect(): void
    {
        Setting::forget('lastfm_session_key');
        Setting::forget('lastfm_username');
    }

    /**
     * Sign and send a request against the authenticated Last.fm API.
     *
     * @param  array<string, string|int>  $params
     */
    public function signedRequest(array $params): array
    {
        $params['api_key'] = ServiceCredentials::value('lastfm', 'api_key');

        $sessionKey = Setting::get('lastfm_session_key');
        if ($sessionKey !== null && !isset($params['sk'])) {
            $params['sk'] = $sessionKey;
        }

        $params['api_sig'] = $this->sign($params);
        $params['format'] = 'json';

        $response = MetadataHttp::request()
            ->asForm()
            ->post(ServiceCredentials::baseUrl('lastfm').'/', $params);

        if ($response->failed()) {
            throw new \RuntimeException("Last.fm request failed ({$params['method']}): HTTP {$response->status()}".($response->json('error') !== null ? ", error {$response->json('error')}: {$response->json('message')}" : ''));
        }

        $data = $response->json() ?? [];

        if (isset($data['error'])) {
            throw new \RuntimeException("Last.fm API error {$data['error']}: ".($data['message'] ?? 'unknown error'));
        }

        return $data;
    }

    /**
     * @param  array<string, string|int>  $params
     */
    private function sign(array $params): string
    {
        ksort($params);

        $signature = '';
        foreach ($params as $key => $value) {
            $signature .= $key.$value;
        }

        return md5($signature.ServiceCredentials::value('lastfm', 'shared_secret'));
    }
}
