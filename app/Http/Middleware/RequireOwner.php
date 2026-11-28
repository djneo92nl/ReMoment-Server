<?php

namespace App\Http\Middleware;

use App\Domain\Owner\CurrentOwner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** For what writes to a person's library, playlists or favorites: a guest gets `401 owner_required` (the web: the chooser). */
class RequireOwner
{
    public function __construct(private CurrentOwner $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->current->isGuest()) {
            return $request->is('api/*') || $request->expectsJson()
                ? response()->json(['error' => 'owner_required', 'message' => 'Choose whose library this is first.'], 401)
                : redirect()->route('owners.index');
        }

        return $next($request);
    }
}
