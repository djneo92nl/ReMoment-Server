<?php

namespace App\Http\Controllers;

use App\Domain\Owner\CurrentOwner;
use App\Domain\Owner\Owners;
use App\Http\Middleware\ResolveOwner;
use App\Models\LibraryOwner;
use Illuminate\Http\Request;

/** The web chooser: whose library is this browser using (a cookie), with the PIN when the owner has one. Open to everyone. */
class OwnerController extends Controller
{
    public function index(CurrentOwner $current)
    {
        return view('owners.index', ['owners' => LibraryOwner::where('is_house', false)->orderBy('name')->get(), 'current' => $current->get()]);
    }

    public function select(Request $request, Owners $owners)
    {
        $data = $request->validate(['owner' => ['required', 'string', 'max:60'], 'pin' => ['nullable', 'string', 'max:20']]);
        $owner = LibraryOwner::where('slug', $data['owner'])->where('is_house', false)->first();
        if ($owner === null) {
            return back()->withErrors(['owner' => 'Unknown profile.']);
        }

        $result = $owners->checkPin($owner, $data['pin'] ?? null, (string) $request->ip());
        if (is_int($result)) {
            return back()->withErrors(['pin' => "Too many attempts. Try again in {$result} seconds."]);
        }
        if ($result === false) {
            return back()->withErrors(['pin' => 'The PIN is incorrect.'])->withInput(['owner' => $owner->slug]);
        }

        return redirect()->intended(route('library.index'))->withCookie(cookie(ResolveOwner::COOKIE, $owner->slug, 60 * 24 * 365));
    }

    public function clear()
    {
        return redirect()->route('owners.index')->withCookie(cookie()->forget(ResolveOwner::COOKIE));
    }
}
