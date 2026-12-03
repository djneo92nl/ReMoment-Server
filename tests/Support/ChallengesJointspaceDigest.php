<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A real Philips TV answers an unauthenticated request with a digest challenge; Guzzle 8 probes
 * for it and refuses a server that gives none. Call this before the test's own Http::fake() so
 * the fake TV challenges first and lets the answered request through to the test's fake.
 */
trait ChallengesJointspaceDigest
{
    protected function fakeJointspaceDigestChallenge(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), ':1926/6/') && !str_ends_with($request->url(), '/pair/request') && $request->header('Authorization') === []) {
                return Http::response('', 401, ['WWW-Authenticate' => 'Digest realm="XTV", nonce="abc123", qop="auth", algorithm=MD5']);
            }

            return null;
        });
    }
}
