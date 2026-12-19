<?php

namespace App\Http\Controllers;

use App\Domain\Cloud\CloudAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lets a device on this server's network play a track that lives on another server of the cloud account: the device
 * asks here (a signed URL this server made), this server reads it through the agent's local door and passes it on,
 * Range included, so scrubbing works. Nothing is stored. See docs/architecture/cloud.md.
 */
class CloudStreamController extends Controller
{
    public function __invoke(Request $request, CloudAgent $agent, int $peer, int $remote): StreamedResponse
    {
        $upstream = Http::withHeaders(array_filter(['Range' => $request->header('Range')]))
            ->withOptions(['stream' => true, 'timeout' => 0, 'connect_timeout' => 10, 'http_errors' => false])
            ->get($agent->peerStreamUrl($peer, $remote));

        $headers = [];
        foreach (['Content-Type', 'Content-Length', 'Content-Range', 'Accept-Ranges'] as $name) {
            if ($value = $upstream->header($name)) {
                $headers[$name] = $value;
            }
        }
        $headers['Cache-Control'] = 'no-store';

        $body = $upstream->toPsrResponse()->getBody();

        return response()->stream(function () use ($body) {
            while (!$body->eof()) {
                echo $body->read(65536);
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, $upstream->status(), $headers);
    }
}
