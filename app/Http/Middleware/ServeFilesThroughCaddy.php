<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sending a file must not hold a PHP thread for as long as the speaker plays it: there are only a few, and PHP's
 * max_execution_time (wall-clock time in FrankenPHP's thread-safe PHP) cuts the transfer after 30 seconds. Where the
 * Caddyfile sets REMOMENT_SENDFILE, a local file response is only its headers and Caddy sends the bytes, Range
 * included. What PHP still sends itself (remote disks, the cloud, other web servers) gets no time limit.
 * See docs/architecture/frankenphp.md.
 */
class ServeFilesThroughCaddy
{
    public function handle(Request $request, Closure $next): Response
    {
        // Only this middleware decides: a client that sends these headers itself would be told a path on the server.
        $request->headers->remove('X-Sendfile-Type');
        $request->headers->remove('X-Accel-Mapping');

        if ($request->server('REMOMENT_SENDFILE') === '1') {
            BinaryFileResponse::trustXSendfileTypeHeader();
            $request->headers->set('X-Sendfile-Type', 'X-Accel-Redirect');
            // Storage locations can be anywhere, so the whole path is passed on; Caddy's file root is `/`.
            $request->headers->set('X-Accel-Mapping', '/=/');
        }

        $response = $next($request);

        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            set_time_limit(0);
        }

        return $response;
    }
}
