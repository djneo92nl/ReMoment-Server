<?php

namespace App\Http\Controllers;

use App\Domain\Cloud\CloudAgent;
use App\Domain\Cloud\CloudImport;
use App\Domain\Storage\StreamUrl;
use App\Integrations\Contracts\PlayStreamUrlInterface;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Settings > ReMoment Cloud > a server of the account: browse its library (read-only, local files), play a track on a
 * device on this server's network, or pick tracks and copy only those here. See docs/architecture/cloud.md.
 */
class CloudBrowseController extends Controller
{
    public function index(Request $request, CloudAgent $agent, int $peer)
    {
        $server = collect($agent->peers())->firstWhere('id', $peer);
        abort_if($server === null, 404, 'That server is not online in your cloud account right now.');

        $q = trim((string) $request->query('q', ''));
        $albumId = (int) $request->query('album', 0);
        $album = $albumId > 0 ? $agent->peerJson($peer, 'api/library/albums/'.$albumId, ['scope' => 'local']) : null;
        $found = $q !== '' && mb_strlen($q) >= 2 ? $agent->peerJson($peer, 'api/library/search', ['q' => $q, 'scope' => 'local']) : null;
        $albums = $album === null && $found === null && $q === ''
            ? ($agent->peerJson($peer, 'api/library/albums', ['sort' => 'added', 'scope' => 'local'])['data'] ?? [])
            : ($found['albums'] ?? []);

        return view('settings.cloud-browse', [
            'peer' => $server,
            'q' => $q,
            'album' => $album,
            'albums' => $albums,
            'tracks' => $found['tracks'] ?? [],
            'devices' => $this->devices(),
            'mirror' => \App\Domain\Cloud\CloudMirror::enabled($peer),
        ]);
    }

    public function play(Request $request, CloudAgent $agent, int $peer)
    {
        $data = $request->validate([
            'track' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:200'],
            'device' => ['required', 'integer', 'exists:devices,id'],
        ]);

        $device = Device::findOrFail($data['device']);
        if (!$device->driver instanceof PlayStreamUrlInterface) {
            return back()->withErrors(['play' => "{$device->device_name} can not play a stream from another server."]);
        }

        try {
            // Now Playing shows where the track really comes from.
            $from = collect($agent->peers())->firstWhere('id', $peer)['name'] ?? null;
            $device->driver->playStreamUrl($this->signedStreamUrl($peer, (int) $data['track']), $from ? "{$data['title']} · {$from}" : $data['title']);
        } catch (\Throwable $e) {
            return back()->withErrors(['play' => "{$device->device_name} did not accept it: ".$e->getMessage()]);
        }

        return back()->with('success', "Playing \"{$data['title']}\" on {$device->device_name}.");
    }

    public function mirror(Request $request, int $peer)
    {
        \App\Domain\Cloud\CloudMirror::set($peer, $request->boolean('on'));

        return back()->with('success', $request->boolean('on') ? 'New music from this server is copied here every hour.' : 'Automatic copying is off.');
    }

    public function import(Request $request, CloudImport $import, int $peer)
    {
        $data = $request->validate([
            'tracks' => ['required', 'array', 'min:1', 'max:200'],
            'tracks.*.id' => ['required', 'integer', 'min:1'],
            'tracks.*.title' => ['required', 'string', 'max:200'],
            'tracks.*.artist' => ['nullable', 'string', 'max:200'],
            'tracks.*.album' => ['nullable', 'string', 'max:200'],
        ]);

        // The form posts every row; the ticked ones also have a `pick[id]` field.
        $picked = array_values(array_filter($data['tracks'], fn ($t) => $request->has('pick.'.$t['id'])));
        if ($picked === []) {
            return back()->withErrors(['import' => 'Tick the tracks you want to copy first.']);
        }

        $result = $import->queue($peer, $picked);
        $note = $result['queued'].' queued'.($result['skipped'] !== [] ? ', '.array_sum($result['skipped']).' skipped (already here or not a file)' : '');

        return back()->with('success', "Copying: {$note}. They appear in the library as they finish.");
    }

    /** The URL a device fetches: this server's address as the device sees it, signed so only this server can hand it out. */
    private function signedStreamUrl(int $peer, int $track): string
    {
        URL::forceRootUrl(StreamUrl::base());
        try {
            return URL::temporarySignedRoute('cloud.stream', now()->addHours(6), ['peer' => $peer, 'remote' => $track]);
        } finally {
            URL::forceRootUrl(null);
        }
    }

    /** @return list<array{id: int, name: string}> devices that can take a stream URL */
    private function devices(): array
    {
        return Device::orderBy('device_name')->get()
            ->filter(fn (Device $d) => $d->driver instanceof PlayStreamUrlInterface)
            ->map(fn (Device $d) => ['id' => $d->id, 'name' => $d->device_name])->values()->all();
    }
}
