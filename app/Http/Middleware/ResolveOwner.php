<?php

namespace App\Http\Middleware;

use App\Domain\Owner\CurrentOwner;
use App\Domain\Profile\Profile;
use App\Models\LibraryOwner;
use App\Models\OwnerToken;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds out which library owner is asking and puts it in `CurrentOwner`; never rejects (a request with no owner is a guest).
 * In order: an owner token (`Authorization: Bearer rmo_...`, for a PIN-protected owner on an app), the `X-Owner: {slug}` header
 * (only for an owner without a PIN), the encrypted `remoment_owner` cookie the web chooser sets after the PIN was right.
 * Admin tokens (`rmt_`) are not owner tokens and the admin routes ignore the owner. Does nothing without a library.
 */
class ResolveOwner
{
    public const COOKIE = 'remoment_owner';

    public function __construct(private CurrentOwner $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->current->set(null);

        if (Profile::allows('library')) {
            try {
                $this->current->set($this->find($request));
            } catch (QueryException) {
                // Before the migration ran (the setup wizard): everybody is a guest.
            }
        }

        return $next($request);
    }

    private function find(Request $request): ?LibraryOwner
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer !== '' && str_starts_with($bearer, OwnerToken::PREFIX)) {
            $token = OwnerToken::findPlain($bearer);
            if ($token !== null) {
                $token->forceFill(['last_used_at' => now()])->saveQuietly();

                return $token->owner;
            }

            return null;
        }

        if ($slug = trim((string) $request->header('X-Owner'))) {
            $owner = LibraryOwner::where('slug', $slug)->first();

            // A PIN-protected owner cannot be claimed by a header alone.
            return $owner !== null && !$owner->hasPin() ? $owner : null;
        }

        if ($slug = (string) $request->cookie(self::COOKIE)) {
            return LibraryOwner::where('slug', $slug)->first();
        }

        return null;
    }
}
