<?php

namespace App\Http\Controllers;

use App\Domain\Artwork\SdCardExport;
use App\Domain\Health\Heartbeat;
use App\Domain\Health\LibraryReports;
use App\Domain\Lastfm\ScrobbleSources;
use App\Domain\Library\DlnaServerRemover;
use App\Domain\Library\LeadingSource;
use App\Integrations\Spotify\MusicPlayerDriver as SpotifyDriver;
use App\Models\Client;
use App\Models\Device;
use App\Models\DeviceMeta;
use App\Models\DlnaServer;
use App\Services\Dlna\DlnaLibraryScanner;
use App\Services\Dlna\DlnaServerDiscovery;
use App\Services\LastfmSessionService;
use App\Services\SpotifyTokenService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function index()
    {
        $appTokenCount = \App\Models\AdminToken::count();
        $deviceCount = Device::count();
        $spotifyConnected = app(SpotifyTokenService::class)->isConnected();
        $lastfmConnected = app(LastfmSessionService::class)->isConnected();
        $dlnaServerCount = DlnaServer::count();
        $storageLocationCount = \App\Models\StorageLocation::count();
        $clientCount = Client::count();
        $pendingClientCount = Client::where('status', 'pending')->count();

        $healthProblems = array_keys(array_filter([
            'Scheduler' => !self::beating(Heartbeat::SCHEDULER),
            'Queue worker' => !self::beating(Heartbeat::QUEUE),
        ]));
        foreach ((new \App\Domain\Health\QueueInspector)->queues() ?? [] as $queue) {
            if ($queue['state'] === 'stuck') {
                $healthProblems[] = "Queue {$queue['queue']}";
            }
        }
        $libraryIssueCount = array_sum(LibraryReports::counts());
        $cloudSummary = \App\Domain\Profile\Profile::allows('library') ? \App\Domain\Cloud\CloudAgent::summary() : '';

        return view('settings.index', compact('healthProblems', 'libraryIssueCount', 'cloudSummary',
            'appTokenCount', 'deviceCount', 'spotifyConnected', 'lastfmConnected',
            'dlnaServerCount', 'storageLocationCount', 'clientCount', 'pendingClientCount',
        ));
    }

    /** Same threshold as the Health page: the scheduler beats every minute. */
    private static function beating(string $key): bool
    {
        $last = Heartbeat::last($key);

        return $last !== null && $last->diffInSeconds(now()) < 180;
    }

    public function spotify(SpotifyTokenService $spotify)
    {
        return view('settings.spotify', [
            'connected' => $spotify->isConnected(),
            'localDevices' => Device::where('device_driver', '!=', SpotifyDriver::class)->orderBy('device_name')->get(),
        ]);
    }

    public function beolink()
    {
        $enabled = \App\Domain\Beolink\BeolinkStream::enabled();
        $devices = Device::orderBy('device_name')->get();

        return view('settings.beolink', [
            'enabled' => $enabled,
            'status' => \App\Domain\Beolink\BeolinkStream::status(),
            'receiver' => $enabled ? \App\Domain\Beolink\BeolinkStream::receiver() : null,
            // B&O devices whose multiroom id is known can be joined; devices of any brand with stream_url can play the stream.
            'hosts' => $devices->filter(fn ($d) => \App\Domain\Beolink\BeolinkStream::jidOf($d) !== null)->values(),
            'players' => $devices->filter(fn ($d) => in_array('stream_url', \App\Domain\Device\DeviceCapabilities::for($d), true))->values(),
        ]);
    }

    public function beolinkLeave()
    {
        \App\Domain\Beolink\BeolinkStream::leave();
        \Illuminate\Support\Facades\Cache::forget('beolink:targets');

        return redirect()->route('settings.beolink')->with('success', 'The receiver left the B&O source.');
    }

    public function lastfm(LastfmSessionService $lastfm)
    {
        return view('settings.lastfm', [
            'connected' => $lastfm->isConnected(),
            'username' => $lastfm->username(),
            'streamingSources' => ScrobbleSources::STREAMING,
            'disabledSources' => ScrobbleSources::disabled(),
        ]);
    }

    public function lastfmSources(Request $request): RedirectResponse
    {
        $enabled = (array) $request->input('sources', []);

        ScrobbleSources::setDisabled(array_diff(array_keys(ScrobbleSources::STREAMING), $enabled));

        return back()->with('success', 'Scrobbling sources saved.');
    }

    public function library()
    {
        return redirect()->route('settings.storage', ['tab' => 'library']);
    }

    public function librarySave(Request $request)
    {
        $validated = $request->validate([
            'leading_source' => ['required', 'in:'.implode(',', LeadingSource::MODES)],
            'concerts_location' => ['nullable', 'string', 'max:200'],
        ]);

        app(\App\Domain\Library\LibrarySettingsAdmin::class)->save([
            'leading_source' => $validated['leading_source'],
            'add_played_tracks' => $request->boolean('add_played_tracks'),
            'playback_loudness' => $request->boolean('playback_loudness'),
            'nts_enabled' => $request->boolean('nts_enabled'),
            'concerts_enabled' => $request->boolean('concerts_enabled'),
            'concerts_location' => $request->input('concerts_location'),
        ]);

        return redirect()->route('settings.storage', ['tab' => 'library'])->with('success', 'Library settings saved.');
    }

    /** How many months of play history to keep (empty = forever); the daily `history:prune` applies it. */
    public function historySave(Request $request)
    {
        $validated = $request->validate(['keep_months' => ['nullable', 'integer', 'min:1', 'max:'.\App\Domain\Stats\PlayRetention::MAX_MONTHS]]);

        app(\App\Domain\Library\LibrarySettingsAdmin::class)->save(['history_keep_months' => $validated['keep_months'] ?? null]);

        return redirect()->route('history.index')->with('success', 'History retention saved.');
    }

    public function mqtt()
    {
        return view('settings.mqtt');
    }

    /** Switches Home Assistant MQTT discovery on or off (off clears every entity) and sets its discovery prefix. */
    public function homeAssistantSave(Request $request)
    {
        $validated = $request->validate(['prefix' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-\/]+$/']]);
        $publisher = app(\App\Domain\HomeAssistant\DiscoveryPublisher::class);
        $wasOn = \App\Domain\HomeAssistant\HomeAssistant::enabled();
        $newPrefix = trim($validated['prefix'] ?? '', '/') ?: 'homeassistant';

        // A changed prefix would orphan the retained configs under the old one: clear them first.
        if ($wasOn && $newPrefix !== \App\Domain\HomeAssistant\HomeAssistant::prefix()) {
            $publisher->remove();
        }
        \App\Domain\HomeAssistant\HomeAssistant::setPrefix($newPrefix);

        $on = $request->boolean('enabled');
        \App\Domain\HomeAssistant\HomeAssistant::setEnabled($on);
        if ($on) {
            $publisher->publishAll(force: true);
        } elseif ($wasOn) {
            $publisher->remove();
        }

        return redirect()->route('settings.mqtt')->with('success', $on ? 'Home Assistant discovery is on.' : 'Home Assistant discovery is off.');
    }

    public function homeAssistantPublish()
    {
        if (!\App\Domain\HomeAssistant\HomeAssistant::enabled()) {
            return redirect()->route('settings.mqtt')->with('error', 'Switch Home Assistant discovery on first.');
        }
        $count = app(\App\Domain\HomeAssistant\DiscoveryPublisher::class)->publishAll(force: true);

        return redirect()->route('settings.mqtt')->with('success', "Published {$count} entities to Home Assistant.");
    }

    /** The `ha:package` YAML as a file (the same text as GET /api/admin/ha/package); `base_url` is the address Home Assistant uses to reach this server. */
    public function homeAssistantPackage(Request $request, \App\Domain\Scenes\HaPackage $package)
    {
        $validated = $request->validate(['base_url' => ['nullable', 'string', 'max:255', 'url:http,https']]);

        return response($package->yaml($validated['base_url'] ?? null ?: \App\Domain\Scenes\HaPackage::defaultBaseUrl()), 200, [
            'Content-Type' => 'application/yaml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="remoment.yaml"',
        ]);
    }

    public function users()
    {
        $appTokens = app(\App\Domain\Admin\AdminTokens::class)->all();
        $peerRequests = \App\Domain\Profile\Profile::allows('file_storage') ? \App\Models\PeerRequest::pending()->get() : collect();

        return view('settings.users', compact('appTokens', 'peerRequests'));
    }

    /** Signs an app out: its token stops working. */
    public function revokeAppToken(\App\Models\AdminToken $token)
    {
        app(\App\Domain\Admin\AdminTokens::class)->revoke($token);

        return redirect()->route('settings.users')->with('status', 'app-signed-out');
    }

    /** Approves or denies another ReMoment server's request to import from this one. */
    public function decidePeerRequest(Request $request, string $id)
    {
        $peer = \App\Models\PeerRequest::pending()->findOrFail($id);
        $request->input('decision') === 'approve' ? $peer->approve() : $peer->deny();

        return redirect()->route('settings.users')->with('status', 'peer-request-decided');
    }

    public function health()
    {
        return view('settings.health');
    }

    public function devices()
    {
        return view('settings.devices');
    }

    public function spotifyConnect(SpotifyTokenService $spotify)
    {
        $spotifyDevices = [];

        if ($spotify->isConnected()) {
            try {
                $api = $spotify->makeApiClient();
                $spotifyDevices = $api->getMyDevices()['devices'] ?? [];

                // Sonos plays Spotify through its own cloud integration: it is the active
                // device in /me/player (restricted, no id) but never in the device list.
                $current = $api->getMyCurrentPlaybackInfo()['device'] ?? null;
                if ($current && !in_array($current['name'], array_column($spotifyDevices, 'name'), true)) {
                    $spotifyDevices[] = $current;
                }
            } catch (\Throwable) {
                // Spotify unreachable — show empty list
            }
        }

        // Local devices excluding the Spotify virtual device
        $localDevices = Device::where('device_driver', '!=', SpotifyDriver::class)
            ->orderBy('device_name')
            ->get();

        // Current mappings: spotify_connect_name → device_id
        $mappings = DeviceMeta::where('key', 'spotify_connect_name')
            ->pluck('device_id', 'value');

        return view('settings.spotify-connect', compact('spotifyDevices', 'localDevices', 'mappings'));
    }

    public function spotifyConnectSave(Request $request)
    {
        $data = $request->validate([
            'mappings' => ['nullable', 'array'],
            'mappings.*' => ['nullable', 'integer', 'exists:devices,id'],
        ]);

        // Remove all existing spotify_connect_name meta entries
        DeviceMeta::where('key', 'spotify_connect_name')->delete();

        foreach ($data['mappings'] ?? [] as $spotifyName => $deviceId) {
            if ($deviceId) {
                DeviceMeta::updateOrCreate(
                    ['device_id' => (int) $deviceId, 'key' => 'spotify_connect_name'],
                    ['value' => $spotifyName],
                );
            }
        }

        return back()->with('success', 'Spotify Connect mappings saved.');
    }

    public function dlna()
    {
        $servers = DlnaServer::orderBy('friendly_name')->get();

        return view('settings.dlna', compact('servers'));
    }

    public function dlnaDiscover(DlnaServerDiscovery $discovery)
    {
        $discovered = $discovery->discover();

        return back()->with('success', 'Found '.count($discovered).' DLNA server(s).');
    }

    public function dlnaScan(DlnaServer $server, DlnaLibraryScanner $scanner)
    {
        if (DlnaServerRemover::isRemoving($server)) {
            return back()->with('error', "{$server->friendly_name} is being deleted.");
        }

        $count = $scanner->scanServer($server);

        return back()->with('success', "Indexed {$count} tracks from {$server->friendly_name}.");
    }

    public function dlnaDestroy(DlnaServer $server)
    {
        if (DlnaServerRemover::isImporting($server)) {
            return back()->with('error', "An import from {$server->friendly_name} is still running. Cancel it first.");
        }

        DlnaServerRemover::queue($server);

        return back()->with('success', "Deleting {$server->friendly_name} and its library. This can take a few minutes.");
    }

    /** The DLNA server switch and the name its clients show (docs/architecture/import-and-dlna-server.md, part C). */
    public function dlnaServerSave(Request $request)
    {
        $validated = $request->validate(['name' => ['nullable', 'string', 'max:60']]);

        \App\Models\Setting::set(\App\Domain\DlnaServer\DlnaServerSettings::ENABLED, $request->boolean('enabled') ? '1' : '0');
        \App\Models\Setting::set(\App\Domain\DlnaServer\DlnaServerSettings::NAME, trim((string) ($validated['name'] ?? '')));

        return back()->with('success', 'DLNA server settings saved.');
    }

    public function clients()
    {
        $clientCount = Client::count();
        $pendingCount = Client::where('status', 'pending')->count();
        $artworkExports = SdCardExport::all();

        return view('settings.clients', compact('clientCount', 'pendingCount', 'artworkExports'));
    }
}
