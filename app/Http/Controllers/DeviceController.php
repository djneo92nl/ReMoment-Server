<?php

namespace App\Http\Controllers;

use App\Domain\Device\Cache\Volume;
use App\Domain\Device\DeviceAdmin;
use App\Domain\Device\DeviceCache;
use App\Domain\Device\DeviceCapabilities;
use App\Domain\Device\DeviceModels;
use App\Domain\Library\LibraryPlayback;
use App\Domain\Library\SpotifyUri;
use App\Http\Controllers\Concerns\FlashesLibraryPlayback;
use App\Models\Device;
use App\Models\Media\Track;
use App\Models\Play;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    use FlashesLibraryPlayback;

    /** The page is the `DeviceFleet` component (filters, cards or table, bulk actions). */
    public function index()
    {
        return view('devices.index');
    }

    public function create()
    {
        $driverConfig = DeviceModels::all();

        return view('devices.create', compact('driverConfig'));
    }

    public function store(Request $request)
    {
        $isVirtual = (DeviceModels::find($request->input('device_brand_name', ''), $request->input('device_product_type', ''))['virtual'] ?? false) === true;

        $validated = $request->validate([
            'device_name' => ['required', 'string', 'max:255'],
            'ip_address' => $isVirtual ? ['nullable', 'string', 'max:255'] : ['required', 'string', 'max:255'],
            'device_brand_name' => ['required', 'string', 'max:255'],
            'device_product_type' => ['required', 'string', 'max:255'],
            'device_driver' => ['required', 'string', 'max:500', fn ($attribute, $value, $fail) => class_exists($value) ?: $fail('That driver class does not exist.')],
            'device_driver_name' => ['nullable', 'string', 'max:255'],
        ]);

        $device = DeviceAdmin::create($validated);

        return $this->fromSettings($request)
            ? redirect()->route('settings.devices')->with('success', 'Device added successfully.')
            : redirect()->route('devices.show', $device)->with('success', 'Device added successfully.');
    }

    public function show(Device $device)
    {
        $device->load('meta');

        $capabilities = DeviceCapabilities::for($device);
        // The page never waits for a device: the volume is what its listener last cached.
        $cachedVolume = Volume::getVolume($device->id);
        $volume = $cachedVolume === false ? null : $cachedVolume;
        try {
            $driver = $device->driver;
            if (method_exists($driver, 'standby')) {
                $capabilities[] = 'standby';
            }
            if (method_exists($driver, 'getSpeakerGroups')) {
                $capabilities[] = 'speaker_groups';
            }
            if (method_exists($driver, 'getSoundModes')) {
                $capabilities[] = 'sound_modes';
            }
        } catch (\Throwable) {
            // driver unavailable — show what we can
        }

        $listenerRunning = DeviceCache::isListenerRunning($device->id);
        $mqttTopic = "remoment/player/{$device->id}";
        $sources = $device->deviceSources()->orderBy('category')->orderBy('friendly_name')->get();

        $totalSeconds = Play::secondsListened(Play::where('device_id', $device->id));

        $stats = [
            'total_plays' => Play::where('device_id', $device->id)->count(),
            'total_seconds' => (int) $totalSeconds,
            'top_artist' => Play::where('device_id', $device->id)
                ->whereNotNull('track_id')
                ->join('tracks', 'plays.track_id', '=', 'tracks.id')
                ->join('artists', 'tracks.artist_id', '=', 'artists.id')
                ->selectRaw('artists.id, artists.name, COUNT(*) as play_count')
                ->groupBy('artists.id', 'artists.name')
                ->orderByDesc('play_count')
                ->first(),
        ];

        return view('devices.show', compact(
            'device',
            'capabilities',
            'volume',
            'listenerRunning',
            'mqttTopic',
            'stats',
            'sources',
        ));
    }

    public function edit(Device $device)
    {
        $driverConfig = DeviceModels::all();

        return view('devices.edit', compact('device', 'driverConfig'));
    }

    public function update(Request $request, Device $device)
    {
        $isVirtual = (DeviceModels::find($request->input('device_brand_name', ''), $request->input('device_product_type', ''))['virtual'] ?? false) === true;

        $validated = $request->validate([
            'device_name' => ['required', 'string', 'max:255'],
            'ip_address' => $isVirtual ? ['nullable', 'string', 'max:255'] : ['required', 'string', 'max:255'],
            'device_brand_name' => ['required', 'string', 'max:255'],
            'device_product_type' => ['required', 'string', 'max:255'],
            'device_driver' => ['required', 'string', 'max:500', fn ($attribute, $value, $fail) => class_exists($value) ?: $fail('That driver class does not exist.')],
            'device_driver_name' => ['nullable', 'string', 'max:255'],
        ]);

        DeviceAdmin::update($device, $validated);

        return $this->fromSettings($request)
            ? redirect()->route('settings.devices')->with('success', 'Device updated.')
            : redirect()->route('devices.show', $device)->with('success', 'Device updated.');
    }

    public function playTrack(Track $track, Device $device, LibraryPlayback $library)
    {
        return $this->flashPlayback(fn () => $library->playTrack($device, $track), $device, $track->name);
    }

    /** Plays a Spotify track that isn't in the library (a "More on Spotify" row). */
    public function playSpotifyTrack(string $spotifyTrackId, Device $device, LibraryPlayback $library)
    {
        return $this->flashPlayback(fn () => $library->playSpotifyUri($device, SpotifyUri::track($spotifyTrackId)), $device, null);
    }

    /** An artist the library lacks, from the Discover shelf: Spotify's own mix of the artist. */
    public function playSpotifyArtist(string $spotifyArtistId, Device $device, LibraryPlayback $library)
    {
        return $this->flashPlayback(fn () => $library->playExternal($device, 'spotify', 'artist', $spotifyArtistId), $device, null);
    }

    public function standby(Device $device)
    {
        try {
            $driver = $device->driver;
            if (method_exists($driver, 'standby')) {
                $driver->standby();
            }
        } catch (\Throwable) {
            // silently ignore if device is unreachable
        }

        return redirect()->route('devices.show', $device);
    }

    public function toggleHidden(Device $device)
    {
        $device->update(['hidden' => !$device->hidden]);

        return back()->with('success', $device->hidden ? "{$device->device_name} hidden." : "{$device->device_name} unhidden.");
    }

    /** Add and edit are also reached from Settings › Devices, and return there. */
    private function fromSettings(Request $request): bool
    {
        return $request->input('from', $request->query('from')) === 'settings';
    }

    public function destroy(Request $request, Device $device)
    {
        DeviceAdmin::delete($device);

        return redirect()->route($this->fromSettings($request) ? 'settings.devices' : 'devices.index')->with('success', 'Device removed.');
    }
}
