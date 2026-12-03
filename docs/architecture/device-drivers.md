# Device Drivers

ReMomentServer uses a driver pattern to support multiple device brands under a common interface. Adding a new brand means creating a driver class that implements the contracts relevant to that device's capabilities.

## Contracts

All contracts live in `app/Integrations/Contracts/`.

| Interface | Methods | Required? |
|-----------|---------|-----------|
| `MusicPlayerDriverInterface` | `__construct(Device $device)` (live playback comes from the listener via `DeviceCache`, not from the driver) | Yes, for all drivers |
| `MediaControlsInterface` | `play()`, `pause()`, `stop()`, `next()`, `previous()` | If device supports transport control |
| `VolumeControlInterface` | `setVolume(int): int`, `getVolume(): int`, `incrementVolume()`, `decrementVolume()`, `mute()`, `unmute()`, `isMuted(): bool` | If device supports volume |
| `SeekInterface` | `seek(int $seconds)` | If device can jump within the current track (Sonos, Spotify, Mozart) |
| `QueueInterface` | `getUpNext(int $limit = 20): QueueItem[]` — tracks after the current one; `[]` when not playing from a queue | If device exposes its play queue (Sonos, Spotify) |
| `QueueAddInterface` / `QueuePlayNextInterface` / `QueueRemoveInterface` / `QueueMoveInterface` / `QueueClearInterface` | `addToQueue(Collection $tracks)` / `playNext(Collection $tracks)` / `removeFromQueue(int $position, ?string $expect)` / `moveInQueue(int $from, int $to, ?string $expect)` / `clearQueue()` — positions as in `getUpNext()`, `$expect` the uri seen there (mismatch → `\InvalidArgumentException`) | One per thing the platform can do: Sonos and UPnP/ReMoment all, ASE all (play next/move unverified), Spotify add only, Mozart add/play next/clear. See `docs/api/queue.md` |
| `ShuffleInterface` | `setShuffle(bool $shuffle)` | If device can switch shuffle with an explicit on/off (Sonos, Spotify, Mozart) |
| `RepeatInterface` | `setRepeat(RepeatMode $mode)` — `Off`, `All`, `One` | If device can set repeat explicitly (Sonos, Spotify, Mozart) |
| `LikeInterface` | `setLiked(bool $liked)` — like/save the playing track | If the service has a per-user library (Spotify) |
| `PowerInterface` | `powerOn()`, `standby()` | If device can be put in standby remotely (ASE, Mozart). `powerOn()` may throw `App\Integrations\Common\UnsupportedOperationException` when only standby works (Mozart) — the API answers 422 |
| `SoundAdjustmentInterface` | `getSoundAdjustment(): SoundAdjustment`, `setSoundAdjustment(?int $bass, ?int $treble, ?bool $loudness)` — throws `InvalidArgumentException` outside the device's range, `UnsupportedOperationException` for a missing part | If device has bass/treble/loudness (ASE, Mozart, Sonos) |
| `BluetoothInterface` | `getBluetooth(): BluetoothState`, `setBluetooth(?bool $discoverable, ?string $reconnectMode)`, `removeBluetoothDevice(string $id)` | If device has Bluetooth pairing (ASE). `BluetoothState::$writable` is false for a platform that can only list paired devices (Mozart's `setup/bluetooth/devices`) |
| `BatteryInterface` | `getBattery(): ?BatteryStatus` | Portable models report charge level and charging state (Mozart `GET /api/v1/battery`, Sonos `:1400/status/batterystatus`); null when this model has no battery. The live value comes from the listener's `BatteryUpdated` event, see CLAUDE.md |
| `SleepTimerInterface` | `getSleepTimer(): SleepTimer`, `setSleepTimer(int $minutes)` | Sleep timer, 0–60 min (ASE). `SleepTimer::$writable` is false on the BeoPlay V1, whose write answers 404; the device silently ignores out-of-range values, so the driver validates and reads back |
| `DigitsInterface` | `sendDigit(int 0-9)` | Number keys for a TV / set-top box source (ASE `VideoPlayerDriver`) |
| `DeviceInfoInterface` | `getDeviceInfo(): DeviceInfo`, `setDeviceName(string)` | If device reports/changes its name, model, firmware (ASE, Mozart, Sonos). `DeviceInfo::$renamable` is false where the platform can't rename (Sonos) |
| `NetworkSettingsInterface` | `getNetwork(): NetworkState`, `setActiveInterface(string)`, `setWiredAddress(bool $dhcp, array $ipv4)`, `joinWifi(string $ssid, ?string $passphrase, ?string $security)` — `InvalidArgumentException` for an interface/setup the device can't use | If device has network settings (ASE). The writes aren't read back: the device may move to a new address |
| `WirelessSpeakersInterface` | `getWirelessSpeakers(): WirelessSpeakersState`, `startWirelessScan()`, `stopWirelessScan()` | WiSA speaker setup (ASE driver, but only listed for models with the hardware: `HardwareFeatures` reads `wisa => true` from `config/devices.php`; only the BeoSound Moment) |
| `WiredSpeakersInterface` | `getWiredSpeakers(): WiredSpeakersState`, `setWiredSpeaker(string $id, ?string $type, ?string $sound)` — `InvalidArgumentException` for an unknown output/type/sound | Speaker type per wired output (ASE driver, but only listed for models with external speakers: `HardwareFeatures` reads `speaker => 'external'` from `config/devices.php`; Essence and Moment) |
| `RemoteControlInterface` | `supportedKeys(): RemoteKey[]`, `sendKey(RemoteKey)` — single remote keys (cursor, OK, back, home, menu, transport, volume, channel, colour keys); the enum is `App\Domain\Device\RemoteKey`. No driver implements it yet and no endpoint exposes it: see [TV devices](tv-devices.md) | For TVs and set-top boxes (planned: Philips, BeoVision) |
| `SourcesInterface` | `getSources(): AvailableSource[]` | If device exposes a source list (ASE only) |
| `SourceActivationInterface` | `activateSource(string $sourceId)` | If device supports switching sources (ASE only) |
| `MultiRoomInterface` | `multiRoomMetaKey()`, `getMultiRoomId()`, `getJoinablePeerIds()`, `getCurrentPeerIds()`, `joinSession(Device $host)`, `leaveSession()` | If device supports multiroom grouping (ASE, Sonos) |
| `SessionHostInterface` | `addListener(string $peerId)` — the host side of a multiroom join: expand this device's experience to the peer with that ID. A guest joins by asking its host to do this | If device can take listeners (ASE: POST on `primaryExperience`; Mozart: `beolink/expand/{jid}`) |
| `LibraryPlaybackInterface` | `playLibraryTrack(Track $track)`, `playLibraryPlaylist(Playlist $playlist)` | If device can stream a local DLNA track/playlist |
| `RadioControlInterface` | `radioPlatform(): string`, `canPlayRadioStation(RadioStation $station): bool`, `playRadioStation(RadioStation $station)` | If device can tune radio stations |
| `ReportsActiveSource` | marker, no methods: the driver's listener reports which source or input is selected (a `Source` on the now playing), so a sub device link on this device can say whether it is active (`LinkState`) | ASE drivers; a host without it keeps its links with an unknown state. See [sub-devices.md](sub-devices.md) |
| `DiscoveryInterface` | `discover(): DiscoveredDevice[]` | Implemented by a discovery service, not the driver itself |

A driver covers a whole platform, but some features need hardware only some models have (WiSA on the Moment). `App\Domain\Device\HardwareFeatures` reads such per-model flags from `config/devices.php`, matched on the device's product type; `DeviceCapabilities::for()` drops a capability the model lacks and the settings API answers `422` for it.

Which driver executes a playback command is not always the device's own: `App\Domain\Device\DeviceRouting::driverFor($device, $contract)` routes it to the Spotify virtual device (a speaker playing Spotify Connect) or to a sub device whose link is active (see [sub-devices.md](sub-devices.md)); code that sends transport, seek, queue or shuffle/repeat/like commands asks it instead of reading `$device->driver`.

The API and UI check these interfaces to determine a device's capabilities at runtime — no separate capability configuration is needed. `App\Domain\Device\Capabilities::forDriver()` maps each contract to its REST capability string (`seek`, `queue`, …) from the driver *class name*, so listing devices never instantiates a driver or touches the network. The current shuffle/repeat/liked values are not read through the driver: the device's listener fires `PlaybackModesUpdated` with a `PlaybackModes` (`shuffle` ?bool, `repeat` ?`RepeatMode`, `liked` ?bool; null = unknown) whenever what it observes changes, which feeds `now_playing.modes` (cache `device:{id}:modes`) and the MQTT `/modes` topic. `MultiRoomInterface::getMultiRoomId()` also writes the platform ID (JID, UUID) to `device_meta` under the key returned by `multiRoomMetaKey()`, so devices can be looked up by peer ID later.

## Existing Drivers

### Bang & Olufsen ASE

**Path:** `app/Integrations/BangOlufsen/Ase/`

- `MusicPlayerDriver` — media controls, volume, sources, source activation, multiroom, radio, the play queue, and (`PlaybackModeControls`, probed on a BeoSound Moment 2026-12-03) `QueueJumpInterface`, `SeekInterface`, `ShuffleInterface`, `RepeatInterface`: jump and seek are `POST PlayQueue/PlayPointer` (`playQueueItemId`, plus `position` in **seconds** for a seek, on the playing item); `GET PlayQueue` reports `random` and `repeat` (`off|repeatAll|repeatCurrentItem`), which only the toggles `POST List/Shuffle` and `List/Repeat` change, so a wanted value is read, toggled and read back (repeat-one is refused where the cycle has none, as on the Moment, and the speaker is left as it was). The listener re-reads them on `PLAY_QUEUE_CHANGED`. The queue's `insert`/`move` links replace the queue from the target on and are not used (see `docs/api/queue.md`). **Tablet-app features that differ per model are gated** (not queue jump, seek, shuffle, repeat: every ASE music player has them; `ase_features` in `config/devices.php`, `HardwareFeatures` entries of the form `[key, value, 'contains']`, only for ASE drivers; override per device with `php artisan ase:feature`; each connector method starts with `AseFeatureGate::assert()`): see [ase-moment-features.md](ase-moment-features.md). Probed on the Moment (2026-12-03): queue jump and seek (seconds) work, shuffle/repeat can be read from `GET PlayQueue` and toggled with the `List/*` posts (so the "no known way to read the state" below is outdated for the Moment, not built yet). Power (both drivers, via `DeviceControls`): `PUT BeoDevice/powerManagement/standby` with `powerState` `standby`, or `on` to wake — the `on` value is unverified against hardware.
- `VideoPlayerDriver` — HDMI/video plus library playback
- `ConverterDriver` — a BeoLink Converter NL/ML (model `BeoLink Converter NL/ML`). **Mostly read-only**: device info and the source list (`DeviceInfoInterface` with `renamable: false`, `SourcesInterface`) and `SessionHostInterface::addListener()` so a player can join the converter's playing source (the converter's jid is stored as `converter_jid`, one of `multiroom_meta_keys`); no transport, volume, power or source activation, because what the converter is sent for those is relayed to the Master Link bus and mostly ignored (see `ase-api-map.md`, "NetworkLink/MasterLink converter"). Its listener is `Services/ConverterListener`, the ASE listener plus the converter's own `NOW_PLAYING_LEGACY` (tuner preset or CD track, shown as "Preset N" / "Track N", once per change) and the `listener` list of `SOURCE` / `SOURCE_EXPERIENCE_CHANGED`: its own jid in it means the Master Link master itself outputs the source, reported as `now_playing.source.playsLocally` (`true` while the Ouverture plays, `false` while only joined players hear it, absent when the notification has no list). A change of the list announces the source again, with the current preset. Presets are pressed through a player that borrowed the converter, see `ConverterDigitTransport`.

Communicates with the B&O ASE REST API on port 8080 via `HttpConnector`. Functionality is split into traits under `Connectors/` (e.g. `MediaControls`, `VolumeControls`, `MultiRoomControls`, `SourcesControls`). Real-time state updates arrive via a long-running HTTP stream handled by `app/Integrations/BangOlufsen/Ase/Services/DeviceListener.php`.

### Bang & Olufsen Mozart

**Path:** `packages/djneo92nl/beo-mozart-php` (protocol) + `packages/remoment/mozart-driver` (ReMoment driver), wired as local Composer path packages — see [Plugin Architecture](plugin-architecture.md).

Covers B&O's newer Mozart platform (Beoconnect Core, Beolab 8/28, Beosound 2 3rd gen/A5/A9 5th gen/Balance/Emerge/Level/Premiere/Theatre), distinct from the older ASE-generation products above.

- `djneo92nl/beo-mozart-php` — pure PHP REST client (`MozartClient`, `Api/{Playback,Sources,Volume,Power,Beolink}Api`) plus a hand-rolled WebSocket notification client (`WebSocket/NotificationClient`). Zero Laravel dependency; runs and tests standalone.
- `remoment/mozart-driver` — `MusicPlayerDriver` implements `MediaControlsInterface`, `VolumeControlInterface`, `SourcesInterface`, `SourceActivationInterface`, `MultiRoomInterface` (via B&O's "Beolink" JID system), `LibraryPlaybackInterface`, `SeekInterface` (`PUT /api/v1/playback/seek`), `ShuffleInterface`/`RepeatInterface` (`PUT /api/v1/playback/queue/settings` with `shuffle` / `repeat: none|all|track`; current values come from a WebSocket notification sniffed by its `{shuffle, repeat}` keys — unverified on hardware, so modes may stay `null` until changed through the API), `PowerInterface` (standby via `PUT /api/v1/state/standby`; the spec has no power-on endpoint, so `powerOn()` throws `UnsupportedOperationException`), and `RadioControlInterface` (reusing the `beoradio` `RadioStationMeta` key ASE already uses — TuneIn is no longer used anywhere in the B&O ecosystem). `Services/DeviceListener` connects to the notification WebSocket and fires the same `NowPlayingUpdated`/`ProgressUpdated`/`NowPlayingEnded`/`VolumeUpdated` events as ASE's listener. `MozartDiscovery` shares ASE's SSDP/UPnP discovery (`UpnpMediaRendererDiscovery`).

Two assumptions are unverifiable without physical hardware and are `config('mozart.*')`-overridable (`packages/remoment/mozart-driver/config/mozart.php`):
- **WebSocket port 9000** — the Mozart OpenAPI spec documents no connection info for real-time notifications at all; port 9000 is a community convention (B&O's official client libraries).
- **SSDP/UPnP discovery** — no Mozart-specific discovery mechanism is documented; `MozartDiscovery` assumes Mozart devices are UPnP MediaRenderers like ASE devices.

Discovery runs through `device:discover` (`MozartDiscovery` is registered under `discoverers`). Its listener (`Services/DeviceListener`, a `DeviceListenerInterface`) is registered under `listeners` in `config/devices.php` and run by `device:listen` / `device:listen-single {id}`.

### Sonos

**Path:** `app/Integrations/Sonos/`

Implements media controls, volume, radio, multiroom, library playback, seek, queue (`getUpNext()` reads the Sonos queue after the current track; empty while streaming radio or line-in), shuffle and repeat. Shuffle and repeat share one AVTransport `PlayMode` string (`NORMAL`, `REPEAT_ALL`, `REPEAT_ONE`, `SHUFFLE_NOREPEAT`, `SHUFFLE`, `SHUFFLE_REPEAT_ONE`), mapped by `Sonos\PlayMode` since duncan3dc/sonos has no repeat-one; the listener reads it on every poll. Uses the `duncan3dc/sonos` library (v3) for UPnP/SOAP communication. **Inputs:** `SourcesInterface` / `SourceActivationInterface` (`Connectors/SourceControls`) for soundbars and line-in speakers. `Sonos\SonosInputs` maps the model (`device_product_type`) to its inputs: `tv` for Ray/Beam/Arc/Playbar/Playbase/Amp (optical or HDMI eARC, always one "TV" input), `line_in` for Five/Play:5/Port/Connect/Amp; other models list none. Activating sets the transport URI to the speaker's own stream (`x-sonos-htastream:{uuid}:spdif`, `x-rincon-stream:{uuid}`) and plays; a grouped follower leaves its group first. The listener reports a track-less transport on one of these URIs as a `NowPlaying` with a `Source` (TV / Line-in), so clients get a source logo. Sonos soundbars also switch to TV by themselves when "TV autoplay" is on in the Sonos app.

### Generic UPnP MediaRenderer

**Path:** `app/Integrations/Upnp/`. The fallback for any audio UPnP/DLNA renderer no dedicated driver claims: transport, volume, seek (the last two when the renderer lists them), and a **server-managed queue** (`Common\DeviceQueue`, shared with the ReMoment player) giving library playback, up next, jump, shuffle and repeat. Listener polls once a second and moves the queue on at the end of a track (gapless where the renderer supports `SetNextAVTransportURI`). A dedicated driver always wins at discovery (`DedicatedDrivers`). See [UPnP renderer](upnp-renderer.md), which also lists what is not built and what could be (native queues, radio, OpenHome).

### WiiM (LinkPlay)

**Path:** `app/Integrations/Wiim/`. `MusicPlayerDriver` extends the generic UPnP driver (server queue over UPnP) and adds the WiiM HTTP API: volume, seek, transport and loop mode for what the WiiM plays itself, inputs and presets as sources, device info, standby, battery; equaliser presets as driver methods without a contract. Polling `Services\DeviceListener`, `WiimDiscovery`, `php artisan wiim:probe`. Built from the vendor document, unverified. See [WiiM](wiim.md).

### Philips Android TV (Jointspace)

**Path:** `app/Integrations/Philips/`. `VideoPlayerDriver` extends the generic UPnP driver for a **paired** Philips Android TV (`php artisan philips:pair {id}`): playback, queue, volume and seek over UPnP, plus `PowerInterface` (standby only), `SourcesInterface` / `SourceActivationInterface` (the TV's apps) and the app in front reported as the playing source. See [Philips TV](philips-tv.md).

### Chromecast (Cast)

**Path:** `app/Integrations/Cast/`. `MusicPlayerDriver` is a Chromecast dongle (model `Google` / `Chromecast`, `standalone => false`): `MediaControlsInterface` and `SeekInterface` over the Cast media namespace (`CastControls`), and `Services\DeviceListener` reads what is casting every 4 s (`CastNowPlaying`; the idle backdrop is not a session). No volume, power, sources or queue: it is meant to be a sub device of the TV it is plugged into (see [sub-devices.md](sub-devices.md)). Added by hand, no discovery. A TV with Chromecast built in is not this driver. Unverified on a real dongle.

### Spotify

**Path:** `app/Integrations/Spotify/`

Virtual device — implements `MediaControlsInterface`, `SeekInterface`, `QueueInterface` (`GET /v1/me/player/queue`), `ShuffleInterface`, `RepeatInterface` (`off`/`context`/`track`) and `LikeInterface` (saves the playing track to Liked Songs; needs the `user-library-modify` scope, requested on connect but not required, so older connections must reconnect to like). The listener reports `shuffle_state`/`repeat_state` from every poll and looks up whether a track is liked once per track (cached under `spotify:liked:{track id}`, which `setLiked()` overwrites); while playback is routed to a mapped local speaker, modes are published for that speaker (`PlaybackModesUpdated` with `routed: true`), and when routing ends or moves the speaker gets its own driver's last values back (`Modes::own()`, else all `null`). Polls the Spotify Web API rather than a local network device; see [Spotify Connect → Local Device Mapping](../../CLAUDE.md) in CLAUDE.md for how it routes playback to a physical device.

#### Spotify routing (one device)

`App\Domain\Device\SpotifyRouting` makes the routed speaker and the Spotify device one device:

- `driverFor(Device, contract)` — the driver that executes a contract for a device. For the routed speaker, the contracts in `DELEGATED_CONTRACTS` (`MediaControlsInterface`, `SeekInterface`, `QueueInterface`, `QueueJumpInterface`, the five queue edit contracts, `ShuffleInterface`, `RepeatInterface`, `LikeInterface`) resolve to the Spotify device's driver; everything else (volume, mute, power, sources, multiroom, radio, library) to the speaker's own. The API `DeviceController` and the `DeviceCard` Livewire component pick drivers through it, so the `instanceof` (422) check sees the merged set.
- `capabilities(Device)` — `Capabilities::forDriver()` plus Spotify's delegated capabilities while routed; used by `DeviceListResource` (and so every endpoint returning devices) and the web device page.
- `visible(Collection)` — drops the Spotify device from a list while the routed speaker is in it; used by `GET /api/devices`, the client endpoints and `/devices`.
- `modesDeviceId(Device)` — where an API mode change is recorded (the routed speaker, also when requested on the Spotify device).
- Modes: `HoldOwnModesWhileSpotifyRouted` (first `PlaybackModesUpdated` listener) keeps each device's own reports in `Modes::own()` and holds them back while Spotify is routed to it; the Spotify listener's `moveModesTo()` calls `restoreOwnModes()` for the previous speaker when routing ends or moves, and clears the Spotify device's modes when playback moves onto a speaker.

The Spotify listener's per-poll logic is `DeviceListener::poll(int $spotifyDeviceId, SpotifyWebAPI $api)`, so it can be tested with a mocked API client (`tests/Feature/SpotifyRoutingTest.php`).

## Where console commands live

Generic commands sit under `app/Console/Commands/{Device,Library,Artwork,Easter}`, one folder per domain. A command that only makes sense for one brand lives in that driver (`app/Integrations/<Brand>/Console/`, e.g. `ase:map`, `spotify:sync-library`) and is registered by an `<Brand>ServiceProvider` (`$this->commands([...])` under `runningInConsole()`) listed in `bootstrap/providers.php`. Discovery is not a per-brand command: implement `DiscoveryInterface` and register it under `discoverers` in `config/devices.php`, and `device:discover` picks it up.

## Adding a New Driver

### 1. Create the driver class

```php
namespace App\Integrations\YourBrand;

use App\Integrations\Contracts\MediaControlsInterface;
use App\Integrations\Contracts\MusicPlayerDriverInterface;
use App\Integrations\Contracts\VolumeControlInterface;
use App\Models\Device;

class MusicPlayerDriver implements MusicPlayerDriverInterface, MediaControlsInterface, VolumeControlInterface
{
    public function __construct(public Device $device) {}

    public function play(): void   { /* call device API */ }
    public function pause(): void  { /* call device API */ }
    public function stop(): void   { /* call device API */ }
    public function next(): void   { /* call device API */ }
    public function previous(): void { /* call device API */ }

    public function getVolume(): int         { return 0; }
    public function setVolume(int $v): int   { return $v; }
    public function incrementVolume(): void  {}
    public function decrementVolume(): void  {}
    public function mute(): void   {}
    public function unmute(): void {}
    public function isMuted(): bool { return false; }
}
```

Only implement the interfaces the device actually supports — the API advertises capabilities based on `instanceof` checks, no other configuration is needed.

### 2. Register the driver in `config/devices.php`

```php
'Your Brand' => [
    'Model Name' => [
        'driver_name' => 'PROTOCOL',   // short identifier shown in UI/API
        'driver'      => \App\Integrations\YourBrand\MusicPlayerDriver::class,
    ],
],
```

Optional model keys next to `driver` and `driver_name`: `virtual`, `wisa`, `speaker` (see `HardwareFeatures`) and `standalone` (`false` for a model that cannot be controlled by itself, such as a Chromecast dongle: when it is connected to a host as a sub device it has no card in the `/devices` grid and is shown on the host's card, see [sub-devices.md](sub-devices.md); a model without the key is standalone).

### 3. Create a device listener (optional)

If the device can push real-time state notifications, create a listener service (e.g. `app/Integrations/{Brand}/Services/DeviceListener.php`) that parses the device's notification format and fires the domain events documented in CLAUDE.md's "Event-Driven Core" section (`NowPlayingUpdated`, `ProgressUpdated`, `NowPlayingEnded`). The event listeners take care of updating the cache, storing history, and publishing to MQTT.

### 4. Create a discovery service (optional)

If the device is discoverable on the network, implement `DiscoveryInterface::discover()` to return `DiscoveredDevice` value objects without persisting them, then add a console command under `app/Console/Commands/` that upserts a `Device` row from the results. See `app/Console/Commands/DeviceDiscovery.php` (UPnP/SSDP) or `SonosDeviceDiscovery.php` for examples, and [Device Discovery](device-discovery.md) for the full discovery flow.

## `HttpConnector`

A lightweight cURL wrapper for JSON APIs, at `app/Integrations/Common/HttpConnector.php`:

```php
$client = new HttpConnector('192.168.1.10:8080');

$client->get('path/to/resource');
$client->post('path/to/resource', ['key' => 'value']);
$client->put('path/to/resource', ['key' => 'value']);
$client->delete('path/to/resource');
```

It sets `Content-Type: application/json`, decodes JSON responses, and has a 10s timeout. `get()` swallows exceptions and returns `[]` on failure; `post`/`put`/`delete` throw `RuntimeException` on a cURL error.

### Default input on wake

`device_meta` `default_source` (set on `/devices/{id}/settings`, "Input") names a source id. `Listeners\Device\SwitchToDefaultSource` (queued, on `DeviceStateChanged`) activates it when a device wakes (standby/unreachable to playing/paused) while no track or radio station is playing, and skips Sonos when it already plays that input. Playback someone started is never overridden.

## Shared building blocks

What the drivers and listeners share instead of each carrying a copy:

- `App\Integrations\Common\ListenerBackoff` (reconnect pause: 1 s, doubling per failure up to 30 s) and `DeviceCache::markListenerAlive()` / `forgetListener()` (the `listener_running_{id}` heartbeat the UI reads) — all four listeners.
- `Common\PlaysDlnaLibrary` — `LibraryPlaybackInterface` for ASE and Mozart: the driver implements `startDlna($url)` and `enqueueDlna($url)`. Sonos replaces its queue wholesale and keeps its own.
- `Common\UpnpMediaRendererDiscovery` — SSDP discovery for ASE and Mozart, each reporting only the models of its `driver_name`.
- `Common\DeviceQueue` — the server-owned queue of the ReMoment player and the generic UPnP driver; `Common\UpnpSoap` — one UPnP service's SOAP control endpoint (faults become exceptions: the "can't do that" codes `UnsupportedOperationException`).
- `Cache\Volume::remember()` (cached volume, else read once from the device) and `MultiRoomId::remember()` (peer id cached a week and kept in `device_meta`).
- `Settings\SoundAdjustment::assertCanSet()` / `AdjustmentRange::assertAccepts()` — the 422 `unsupported` / `invalid` checks of a bass/treble/loudness change.
- `Capabilities::contractFor($capability)` (the contract behind a capability string) and `DeviceModels` (the brands and models of `config/devices.php`, without its non-brand settings).

