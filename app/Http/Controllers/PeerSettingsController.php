<?php

namespace App\Http\Controllers;

use App\Domain\Import\PeerService;
use App\Models\Peer;
use Illuminate\Http\Request;

/** Settings > Other servers (admin): the ReMoment servers this one imports from. */
class PeerSettingsController extends Controller
{
    public function index()
    {
        return view('settings.peers', ['peers' => Peer::orderBy('name')->get()]);
    }

    public function store(Request $request, PeerService $peers)
    {
        $data = $request->validate(['url' => ['required', 'string', 'max:255']]);

        try {
            $peer = $peers->connect($data['url'], (string) config('app.name'));
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['url' => $e->getMessage()])->withInput();
        }

        return back()->with('success', $peer->status === Peer::ACTIVE ? "{$peer->name} is already connected." : "Asked {$peer->name}. Its admin must approve the request under Settings > Admin & Apps, then press Check here.");
    }

    public function refresh(Peer $peer, PeerService $peers)
    {
        try {
            $status = $peers->refresh($peer);
        } catch (\Throwable $e) {
            return back()->withErrors(['url' => 'That server did not answer: '.$e->getMessage()]);
        }

        return back()->with('success', match ($status) {
            Peer::ACTIVE => "{$peer->name} approved: you can import from it.",
            Peer::DENIED => "{$peer->name} denied the request.",
            Peer::EXPIRED => "The request to {$peer->name} expired: add it again.",
            default => "{$peer->name} has not answered yet.",
        });
    }

    public function destroy(Peer $peer)
    {
        $peer->delete();

        return back()->with('success', 'Forgotten. Sign "Import peer" out on that server under Settings > Admin & Apps to revoke the token there.');
    }
}
