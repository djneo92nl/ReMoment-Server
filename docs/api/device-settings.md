# Device settings API

Settings that change how a device behaves rather than what it plays. Each lives behind its own capability, so a client only offers what `GET /api/devices` lists in `capabilities`. The API is the same for every platform; what a platform can't do is a capability it doesn't list, or a `writable: false` / `422 unsupported`.

No authentication, like the rest of the REST API, **except the network endpoints**: `GET /api/devices/{id}/network` and the three `PUT …/network/*` writes need the admin bearer token (`401 unauthenticated` without it, see [admin-auth.md](admin-auth.md)), because a wrong value can lock a device out (decided 2026-10-26, applied 2026-11-21). **Renaming (`PUT /info`) stays open** (harmless and easy to undo). This is a breaking change for any client that changed network settings without a token; the ESP clients do not use these endpoints so far, and a firmware that wants them needs a token (it can sign in at `POST /api/admin/login`). The web page `/devices/{id}/settings` is open to everyone like the controls; its network section and renaming need the admin login (`DeviceSettings::ADMIN_SECTIONS`; the web page keeps its own rule and is not part of this decision).

Errors, as for the controls: `503 unreachable`, `422 unsupported` (device lacks the capability, or the one operation), `422 invalid` (value outside the range / unknown mode / unknown paired device), `502 driver_error` (the device failed, or answered but did not apply the change — every write is read back). Validation errors are Laravel's `422 { message, errors }`.

| Capability | B&O ASE | Mozart | Sonos | Spotify |
|---|---|---|---|---|
| `sound_adjustment` | bass/treble ±10, loudness | bass/treble/loudness; ranges from `sound/features` | bass/treble ±10, loudness | – |
| `bluetooth` | pairing mode, reconnect mode, paired list, remove | paired list only (`writable: false`) | – | – |
| `device_info` | name, model, firmware, MAC; rename | model, firmware (`softwareupdate`); rename. The API can't read the name back, so ReMoment's own is shown | room name, model, firmware, MAC; **no rename** (`renamable: false`) | – |
| `sleep_timer` | 0–60 min | – | – | – |
| `digits` | – (**BeoPlay V1** only: `VideoPlayerDriver`) | – | – | – |
| `network_settings` | wired/Wi-Fi status, switch interface, wired DHCP/static, join Wi-Fi | – | – | – |
| `wireless_speakers` | WiSA scan — **BeoSound Moment only** (see below) | – | – | – |
| `wired_speakers` | speaker type per wired output — **Essence and Moment** (models with external speakers) | – | – | – |

Mozart and Sonos are built from the Mozart OpenAPI spec and the Sonos library, **not yet tried on real hardware** (none was reachable). Treat their first run as unverified: report anything that looks off.

## Sound adjustment — `sound_adjustment`

```
GET /api/devices/{id}/sound-adjustment
→ { "bass":   { "value": 1, "min": -10, "max": 10, "step": 1 },
    "treble": { "value": 0, "min": -10, "max": 10, "step": 1 },
    "loudness": true }

PUT /api/devices/{id}/sound-adjustment     body: any of { "bass": 3, "treble": -2, "loudness": false }
→ the new state, as above
```

A part the device doesn't have is `null` (and `422 unsupported` if you set it). Ranges come from the device, so read them instead of assuming ±10.

## Bluetooth — `bluetooth`

```
GET /api/devices/{id}/bluetooth
→ { "enabled": true, "discoverable": false,
    "reconnect_mode": "manual", "reconnect_modes": ["manual", "automatic", "disabled"],
    "writable": true,
    "devices": [ { "id": "…", "name": "Remko iPhone", "address": "AA:BB:…", "connected": true } ] }

PUT /api/devices/{id}/bluetooth            body: any of { "discoverable": true, "reconnect_mode": "automatic" }
→ the new state

DELETE /api/devices/{id}/bluetooth/devices/{deviceId}     → the new state
```

To pair a phone: `PUT { "discoverable": true }`, pair from the phone, poll `GET` until it appears in `devices`, then `PUT { "discoverable": false }` (the device does not switch it off by itself). `reconnect_modes` is empty and `writable` false when the platform can only list devices.

A paired device's `id` is URL-encoded by the device (`FC%3aB2%3a14%3a…`); `DELETE` accepts it encoded or decoded. Verified on an Essence Mk2: the list shape (`id`, `deviceName`, `deviceAddress`, `connected`, `paired`; entries with `paired: false` are left out), toggling `discoverable`, pairing a device, and removing one through the item's own `_links./relation/delete`. The device answers the `DELETE` before it has applied it, so the driver waits (up to about 4 s) until the device is gone from the list and answers `502` if it never is. Not yet exercised on hardware: `reconnect_mode` changes.

## Volume limits

Not a capability: any device with `volume_control` can have them. A maximum volume, and a lower one during quiet hours (`quiet_from` to `quiet_until`, `HH:MM` in the server's timezone, may run past midnight).

```
GET /api/devices/{id}/volume-limits         → { "max": 60, "quiet_max": 25, "quiet_from": "22:00", "quiet_until": "07:00", "limit": 60 }
PUT /api/admin/devices/{id}/volume-limits   body: any of { max, quiet_max, quiet_from, quiet_until } (null clears one)   → the same object   (admin token)
```

`limit` is the limit that applies now (`null`: none) and is also `volume_limit` on every device in `GET /api/devices` and the detail, so a client can cap its slider.

Where it is enforced (`App\Domain\Device\VolumeLimits`):

- `PUT /api/devices/{id}/volume` (also the MCP `volume` tool and scenes) and the web sliders set at most the limit; the answer is the level that was set, so `{ "volume": 80 }` can answer `{ "volume": 60 }`.
- A device that reports a higher volume (the wheel on the speaker, a remote, its own app) is set back to the limit by the `EnforceVolumeLimit` listener on `VolumeUpdated`, at most once per 3 seconds.
- Every minute the scheduler lowers a device whose cached volume is above the limit, which is what applies the quiet-hours limit when quiet hours begin.

The web card is "Volume limits" on `/devices/{id}/settings`, shown to the admin only. Not verified on real speakers: how each brand behaves when it is turned up and set back at once.

## Sleep timer — `sleep_timer`

```
GET /api/devices/{id}/sleep-timer          → { "value": 0, "min": 0, "max": 60, "step": 1, "writable": true }
PUT /api/devices/{id}/sleep-timer          body: { "minutes": 30 }     (0 cancels)
→ the new state
```

`value` is the minutes set; the device goes to standby when it runs out. The BeoPlay V1 reports the timer but is `writable: false` (its `PUT` answers `404 Not implemented`), so `PUT` gives `422 unsupported`. The device ignores an out-of-range value and still answers 200, so the server checks the range (`422 invalid`) and reads the value back (`502` if not applied). Verified on an Essence Mk2 (read, same-value write, rejection of 61); a real change was not tried.

## Number keys — `digits`

```
POST /api/devices/{id}/digits              body: { "digits": "105" }   (1–8 characters, 0–9)
→ { "status": "ok", "digits": "105" }
```

Presses the keys in order on the active TV / set-top box source, e.g. a channel number. Calls `POST BeoZone/Zone/Digits {"digits": N}` once per digit on the BeoPlay V1 (the only model with it). Verified to answer `200`; the effect on a set-top box was not observed.

## Device info — `device_info`

```
GET /api/devices/{id}/info
→ { "name": "Woonkamer Speakers", "product_type": "BEOSOUND_ESSENCE_MK2", "firmware": "6.7.58710.100086671", "mac_address": "B0:D5:…", "renamable": true }

PUT /api/devices/{id}/info                 body: { "name": "Kitchen" }     (1–64 characters)
→ the new info
```

`renamable` is false where the platform can't rename (Sonos: `PUT` answers `422 unsupported`); `product_type`, `firmware` and `mac_address` are `null` when the platform doesn't report them. A rename is written to the device and to ReMoment's own `device_name`.

## Network — `network_settings` (admin token)

```
GET /api/devices/{id}/network
→ { "active_interface": "wireless", "interfaces": ["wired", "wireless"], "internet_reachable": true,
    "wired":    { "type": "wired", "status": "inactive", "dhcp": true, "address": null, "subnet_mask": null, "gateway": null, "preferred_dns": null, "alternative_dns": null, … },
    "wireless": { "type": "wireless", "status": "connected", "ssid": "IDiot", "frequency": "5ghz", "quality": "excellent", "signal": -55, "security": "wpa2PskTkip", "dhcp": true, "address": "192.168.1.103", … },
    "wifi_networks": [ { "ssid": "IDiot", "frequency": "2.4ghz", "security": "wpa2PskTkip", "configured": true, "active": true } ] }

PUT /api/devices/{id}/network/interface    body: { "interface": "wired" | "wireless" }
PUT /api/devices/{id}/network/wired        body: { "dhcp": true }   or   { "dhcp": false, "address", "subnet_mask", "gateway", "preferred_dns"?, "alternative_dns"? }
PUT /api/devices/{id}/network/wifi         body: { "ssid": "Guest", "passphrase": "…"?, "security": "wpa2PskTkip"? }
→ { "status": "ok", "message": "Applied. …" }
```

- **The writes do not read back.** A new interface, static address or Wi-Fi network can move the device to another IP, so the answer is only `{status: ok}`: wait, then `GET /network` (it may be on a new address; discovery will find it).
- A passphrase is accepted but never returned, by this API or the web page. A device's known networks are listed without it.
- `interfaces` never contains `none` (it would cut the device off), and `wireless` is refused with `422 invalid` when no Wi-Fi network is set up. A static setup is validated first (IPv4 addresses, contiguous mask, gateway inside the subnet); a bad one is `422 invalid` and nothing is sent.
- The device cannot scan for Wi-Fi networks and its known-networks list is session-protected (`Session ID is missing`), so joining means typing the name; forgetting a network is not offered.
- **Not yet applied on hardware.** The bodies come from the device's own error messages when probed with invalid values (they were rejected, nothing changed): `PUT BeoDevice/networkSettings/` takes `{"profile": {"networkSettings": {"activeInterface": …}}}`, `PUT …/wired` takes `{"wired": {dhcp, ipv4}}`, `PUT …/wireless` takes `{"wireless": {"activeNetwork": {ssid, passphrase, encryption, dhcp, configured}}}`. A device may still want more fields (Bluetooth did): the answer then names the missing key as a `502`.

## Wireless speakers (WiSA) — `wireless_speakers`

```
GET  /api/devices/{id}/wireless-speakers          → { "scan": "notInitiated", "scanning": false, "speakers": [ { "id": "…", "name": "…", "state": "…" } ] }
POST /api/devices/{id}/wireless-speakers/scan     body: { "action": "start" | "stop" }   → the new state
```

**Only the BeoSound Moment has the WiSA hardware.** Every ASE speaker answers these endpoints (the Essence even lists `SPEAKER_WIRELESS_SETUP`), so the driver can't tell: the model flag `wisa => true` in `config/devices.php` decides, matched on the device's *Product* (`device_product_type`). Any other model — Essence, V1, M3, M5 — does not list the capability and answers `422 unsupported`. A Moment whose Product is empty is not recognised: set it to "BeoSound Moment" on the device's edit page.

Unverified on hardware (the Moment was unreachable): the body of a scan (taken from the BeoNetRemote Postman collection), the scan states (anything but `notInitiated`/`stopped`/`done`/… counts as scanning) and the shape of a speaker entry (read from `id`/`address`/`name`/`friendlyName`/`state`/`status`).

## Wired speakers — `wired_speakers`

```
GET /api/devices/{id}/wired-speakers
→ { "speakers": [ { "id": "pl_1", "position": "left", "connected": true, "type": "Beolab 4", "types": ["None", "Beolab 1", … "Beolab Penta", "Beovox 1", "Beovox 2", "Other", "Line"], "sound": "none", "sounds": ["none", "localizationNoise"] }, { "id": "pl_2", "position": "right", … } ] }

PUT /api/devices/{id}/wired-speakers/{id}      body: { "type": "Beolab 4" }   and/or   { "sound": "none" }
→ the new state, as above
```

- `connected` is whether the device senses a speaker on the output. `types` is what the device lists; a value outside it is `422 invalid`. A write is read back, so a change the device ignores is a `502`.
- `sound: "localizationNoise"` plays a test noise on the output so you can tell which speaker it is. The web page never starts it; it only offers a Stop button when one was left on.
- **Which models:** the ones with external speakers, `speaker => 'external'` in `config/devices.php`: **BeoSound Essence and BeoSound Moment**. The Beoplay M3 and M5 have built-in speakers and no such outputs, but their firmware answers the same endpoint, so the model decides, not the API (`422 unsupported` for them). The device's *Product* must be set to the model name.
- The Essence reports an empty list of types (its own web UI still offers a choice), so the driver falls back to the 34 names a Moment lists. **Unverified on an Essence:** whether it accepts those names.
- **Verified on a Moment:** the body `PUT …/SpeakerWiredSetup/{id}` with `{"speaker": {"type": …}}` (a bad type: `Invalid speaker type`, a bad sound: `Invalid SpeakerSound`), and a real change of the left output to `Beolab 4`.

## DLNA servers — `device_media_server` (admin token)

Which DLNA server the speaker takes its own library from (BeoSound Moment; other ASE models once switched on with `ase:feature`). Selecting ReMoment makes the speaker walk our DLNA tree (`docs/architecture/dlna-server.md`).

```
GET  /api/devices/{id}/media-servers
→ { "expert_mode": true, "browse_for_artist_images": true,
    "servers": [ { "id": "8747878b-…", "name": "ReMoment", "ip": "192.168.1.242", "selected": true, "status": "harvestDone",
                   "scanning": false, "can_harvest": true, "this_server": true }, … ] }
PUT  /api/devices/{id}/media-servers/{server}          body: { "selected": true }
POST /api/devices/{id}/media-servers/{server}/harvest  (no body)
```

- `{server}` is the UUID without `uuid:`. Both writes answer the new state. Selecting deselects the others and the speaker scans the new one (`scanning`); a speaker that does not switch is `502`. Selecting the selected one writes nothing.
- A harvest is only offered for the selected server (`can_harvest`); another is `422 unsupported`. An unknown id is `422 invalid`.
- MCP: `device_media_server` (ADMIN). Verified on a Moment (fw 2.2.29827), see `docs/architecture/ase-moment-features.md`.

## Speaker settings — `default_volume`, `regional_settings`, `power_timeouts`, `line_in_sensitivity`

What a B&O ASE speaker keeps itself (BeoSound Moment; other models once switched on with `ase:feature`). Reading is open, writing needs the admin token. Every write is read back (`502` when the speaker did not apply it) and a number outside the range the speaker gives is `422 invalid` before anything is sent (the speaker would ignore it and still answer 200).

```
GET|PUT /api/devices/{id}/default-volume       PUT { "value": 25 }
→ { "value": 20, "min": 20, "max": 50, "step": 1, "writable": false }
GET|PUT /api/devices/{id}/regional-settings    PUT { "country"?: "NL", "language"?: "nl_NL", "region"?, "date_time_mode"?: "Automatic"|"Manually" }
→ { "country": { "value": "NL", "options": ["AD", …], "writable": true }, "language": {…}, "region": {…}, "date_time_mode": {…},
    "time_zone": "Automatic", "time_zone_offset": "UTC+01:00", "daylight_saving": "Automatic", "in_daylight_saving": false, "date_time": "2026-12-03T23:01:38" }
GET|PUT /api/devices/{id}/power-timeouts       PUT { "idle"?: 30, "play"?: 24 }   (minutes, 0 = off)
→ { "idle": { "value": 30, "min": 0, "max": 60, "step": 1, "writable": true }, "play": { "value": 24, "min": 0, "max": 24, … } }
GET|PUT /api/devices/{id}/line-in-sensitivity  PUT { "sensitivity": "high"|"medium"|"low"|"disabled" }
→ { "value": "medium", "options": ["high", "medium", "low", "disabled"], "writable": true }
```

- **Default volume is read-only on a Moment**: `Volume/Speaker/DefaultLevel` lists no `_capabilities` there (it was 20, the bottom of the speaker range). `writable` follows what the speaker says, so a model that lists `defaultLevel` as editable can be written (`{"defaultLevel": N}`, **an unverified guess**); otherwise `422 unsupported`.
- **Verified on a Moment (fw 2.2.29827), same value written back so nothing changed:** every other write wraps the value twice, `{"idleTimeout":{"timeout":30}}`, `{"language":{"language":"nl_NL"}}`, `{"lineInSettings":{"sensitivity":"medium"}}`; the bare value is a `400 An object is expected`. The `country`, `region` and `date_time_mode` bodies follow the same pattern (their 400 names the same key) but were not written. Time zone and daylight saving are read-only.
- The speaker's lists (countries, languages, sensitivities, ranges) come from its own `_capabilities`; the play timeout goes to 24, the idle timeout to 60.
- MCP: the `device_settings` tool takes `default-volume`, `regional-settings`, `power-timeouts` and `line-in-sensitivity` as `setting`.

## ASE notes
- `BeoDevice/bluetoothSettings/deviceSettings` rejects partial bodies (`A string was expected. Key: deviceName`) and demands `bluetoothOn` although it is read-only, so the driver reads, merges and writes the whole object.
- `Sound/Adjustment` takes `{"adjustment": {bass, treble, loudness}}`.
- `PUT BeoDevice/networkSettings/…` bodies: see Network above.
- Only `MusicPlayerDriver` has these; the V1's `VideoPlayerDriver` has none of these resources (see `docs/architecture/ase-api-map.md`).

## Mozart and Sonos notes
- Mozart: a missing answer from the device is an error (`502`), never an empty list: the client returns `null` for a failed GET and the driver refuses to read that as "no devices". Bass/treble ranges are read from `GET /api/v1/sound/features` (first role that has the feature); writes are `PUT sound/settings/adjustments/{bass,treble,loudness}` with `{ "value": … }` and are not read back, so a `GET` straight after may still show the old value.
- Sonos: `RenderingControl` bass/treble (−10…10) and loudness; the name is the room name, firmware and MAC come from `DeviceProperties/GetZoneInfo` (left `null` if the speaker doesn't answer).
- The Mozart client additions (`SoundApi`, `ProductApi`, `BluetoothApi`) live in the `beo-mozart-php` git submodule, which needs its own commit.
