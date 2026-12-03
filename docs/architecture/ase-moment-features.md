# BeoSound Moment: the tablet's API features in the ASE driver (plan)

Status: **plan (2026-11-29). Phase 0 probe done 2026-12-03 (results below, they change the shuffle/repeat design); phase 1 (the gate) and phase 2 (queue jump, seek, shuffle/repeat, listener modes, safe play-next/move; vote deferred) built 2026-12-03.** Goal: everything the Moment's own tablet app (the "Jukebox", `com.bang_olufsen.beomoment` 2.2.2.3900) does against the speaker, done by the ASE driver, so a Moment with a dead tablet is fully usable from ReMoment. Every new feature is **gated to the BeoSound Moment** first and opened per model only after it is tried on that model (Essence Mk2, M3, M5, V1, converter).

Source of the gap list: the decompiled tablet app (`bnrc/` = its BeoNetRemote client) compared with `app/Integrations/BangOlufsen/Ase`, cross-checked with the Moment's `ase:map` (`storage/app/ase-maps/192.168.1.29-beosound-moment-soundheart.json`, fw 2.2.22636). Bodies below come from the app's request code; **none of the writes is verified on hardware** unless marked.

## What the tablet does that the driver does not

| # | Area | API (Moment) | Tablet code | Driver today |
|---|---|---|---|---|
| 1 | Jump to a queue item | `POST BeoZone/Zone/PlayQueue/PlayPointer` `{"playPointer":{"playQueueItemId":"…"}}` | `PlayPointerResource` | – |
| 2 | Seek | same, `{"playPointer":{"playQueueItemId":"…","position":N}}` | `buildModifySeekPositionRequest` | – (docs say "no seek on ASE") |
| 3 | Shuffle / repeat as a state | `PUT` on the queue's `/relation/modify`, `{"random":"off\|random"}`, `{"repeat":"off\|repeatCurrentItem\|repeatAll"}`; current values are in `GET PlayQueue` (`random`, `repeat`) | `PlayQueue.buildModify{Random,Repeat}Request` | toggles only (`List/Shuffle`, `List/Repeat`), and the Moment's `List` has **no** features |
| 4 | Insert before/after an item, move | item links `/relation/insert`, `/relation/move` (`?movebeforeid={id}`, empty POST) | `PlayQueueItem` | own `?id=` insert/move (works, unverified on Moment) |
| 5 | Deezer Flow like/dislike | item link `/relation/vote`, templated `voteaction=up\|down`, empty PUT | `buildVoteRequest` | – |
| 6 | Browse the speaker's content | `BeoContent/music/{deezerProfile,dlnaProfile,moodWheelProfile}`, `BeoContent/radio/netRadioProfile/favoriteList`, paged (`offset`, `count`, `total`, `revision`), followed by `_links` relations (`/relation/album`, `/relation/track`, `/relation/playlist`, `/relation/genre`, `/relation/station/themed`, `/relation/moodwheelitem`, `/relation/subitems`, …) | `content/profiles/*` | – (only `playDeezerTrack/Playlist` by id, unused) |
| 7 | Play any content item | `POST BeoZone/Zone/PlayQueue[?instantplay]` `{"playQueueItem":{…}}`; the queue's `_capabilities.supportedItems` lists what the Moment accepts: `track`/`album`/`artist`/`playList` (`dlna`, `deezer`), `station` (`deezer`, `tuneIn`), `favoriteList` (`netRadio`), `favoriteListStation`, `moodWheelItem` | `PlayQueueItem.from(content)` | track/playlist by id only |
| 8 | Streaming accounts on the speaker | `BeoDevice/credentials/credential` create (`?sessionId=`), modify, delete; services on the Moment: `deezer`, `tuneIn`, `spotify`, `beoCloud` | `CredentialsProfile` | – (`ApiMapper` treats it as opaque) |
| 9 | Encrypted secrets | `POST BeoSecurity/Sessions` `{"publicKey":"<PEM>"}` → `{sessionId, sessionKeyAndIv}` | `Certificate`, `Sessions` | – |
| 10 | Join Wi-Fi with a passphrase | `wireless/networks` create needs a `BeoSecurity` session (see `ase-api-map.md`) | `NetworkSettingsProfile` | `joinWifi()` sends the passphrase in clear to `wireless`, unverified |
| 11 | Default (start-up) volume | `PUT BeoZone/Zone/Sound/Volume/Speaker/DefaultLevel` | `VolumeDefaultLevelResource` | – (has `Range`) |
| 12 | DLNA server the speaker uses | `BeoDevice/dlnaSettings` (server list, `selected`, `expertMode`, `browseForArtistImages`); `BeoDevice/harvestSettings` (`action: harvest\|none`) | `DlnaSettingsProfile`, `HarvestSettingsProfile` | – |
| 13 | Regional | `BeoDevice/regionalSettings/{country,region,language,dateTimeMode}` (+ `dateTime`, `timeZone`, `daylightSaving` in the app) | `RegionalSettingsProfile` | – |
| 14 | Power timeouts | `BeoDevice/powerManagement/{idleTimeout,playTimeout}` | `PowerManagementProfile` | standby, sleep timer only |
| 15 | Line-in sensitivity | `BeoDevice/lineInSettings` (`high\|medium\|low\|disabled`) | `LineInSettingsProfile` | – |
| 16 | Net radio buffer | `BeoZone/Zone/Sound/BufferSetup` (read) | `BufferSetupResource` | – |
| 17 | Linked products | `PUT BeoZone/System/Products/{jid}` `{"products":{borrowSource, borrowPriority, irReroute, integrate}}`, `DELETE` | `SystemProduct` | read only (converter borrow is done by hand, see `ase-api-map.md`) |
| 18 | Association (controller ↔ speaker) | `BeoDevice/association/weak` list/create `{"associated":…}`/delete | `AssociationProfile` | – |
| 19 | Software update | `BeoDevice/softwareUpdate/{mode,state}` | `SoftwareUpdateProfile` | – |
| 20 | Terms, logs, modules, factory reset | `termsAndConditions/acknowledgement`, `logReporting/*`, `modulesInformation`, `factoryReset/{configurationState,factoryReset}` | the matching profiles | – |
| 21 | Notifications | `PLAY_QUEUE_CHANGED`, `CONTENT_*_CHANGED`, `CREDENTIAL_CHANGED`, `HARVEST_PROGRESS_INFORMATION`, `SOFTWARE_UPDATE_STATE`, `SYSTEM_PRODUCT_CHANGED`, `STREAMING_STATUS`, … | `BnrNotification` | listener handles `SOURCE`, `VOLUME`, `PROGRESS_INFORMATION`, `NOW_PLAYING_*` |

Not on the Moment (absent from its map), so out of this plan's Moment scope but kept for the other-model phase: headphone volume (range `0/0`), `BeoZone/System/Settings` (network delay), `remoteControlPairing`, the video `CommandsApi` keys (`Cursor/*`, `Menu/*`, colour keys: those belong to `RemoteControlInterface`, see `tv-devices.md`).

On the Moment but not used by the tablet, so not in scope: `BeoHome/trigger/{timerList,triggerSequenceList}`, `BeoZone/Zone/Light`.

## Gating

Every capability below is implemented in the shared ASE `MusicPlayerDriver` (one class for all ASE models), so without a gate it would show up on every ASE device. The gate reuses `HardwareFeatures`, which `DeviceCapabilities::for()` already applies.

1. **Model list in `config/devices.php`:** a new key `ase_features`, a list of feature keys verified on that model.

   ```php
   'BeoSound Moment' => [
       // ...
       'ase_features' => ['vote', 'device_content',
                          'streaming_accounts', 'default_volume', 'device_media_server', ...],
   ],
   ```

> **Built (phase 1):** `Ase\AseFeatureGate` (feature keys, model list, override, `assert()`), `HardwareFeatures` `contains` entries for `vote device_content streaming_accounts device_media_server default_volume regional_settings power_timeouts line_in_sensitivity`, `ase:feature`, `ase_features_override` in the device list/detail JSON, `tests/Feature/AseFeatureGateTest.php`. No model lists anything yet. **Queue jump, seek, shuffle and repeat are not gated** (decided 2026-12-03: every ASE music player has them, so they come from the driver's contracts alone, and stay off the V1 and the converter because those use other driver classes). The gate applies to the music, video and converter ASE drivers.

2. **`HardwareFeatures`:** `REQUIRES` gets entries of a new form, `'vote' => ['ase_features', 'vote', 'contains']`, so `has()` checks list membership. The check applies only to ASE drivers (`is_a($device->device_driver, Ase\MusicPlayerDriver::class, true)` and the video driver). Otherwise Sonos and Spotify would lose `seek`, `shuffle` and `repeat`. A test covers that: Sonos and Spotify keep their capabilities.
3. **Per-device override for testing other models**, so no config edit or deploy is needed. Add `php artisan ase:feature {device} {feature} --on|--off|--reset`, an admin command that writes `device_meta` key `ase_features_override` (JSON `{feature: bool}`). `HardwareFeatures` reads the override before the model list. The device page and `GET /api/devices/{id}` show `ase_features_override` so a test state is never invisible. Overrides are for the device lab. A feature goes into the model list only once it has been verified.
4. **Driver-side guard as well:** each new connector method starts with `AseFeatureGate::assert($this->device, 'vote')`, which throws `UnsupportedOperationException` (and so the API answers `422 unsupported`). This covers paths that skip `DeviceCapabilities` (MCP, scenes, the feature engine's PHP features).

Model names are matched on `device_product_type` as today (`BEOSOUND_MOMENT_SOUNDHEART` → "BeoSound Moment").

## Design per area

### A. Queue position, seek, shuffle, repeat, vote (#1–5)

New connector `Connectors/PlayPointerControls` plus additions to `PlayQueueControls`:

- `QueueJumpInterface::skipToQueuePosition(int $position)`: read the queue (`offset`/`count` as `getUpNext()` does), take the item at that position and `POST PlayQueue/PlayPointer {"playPointer":{"playQueueItemId": id}}`.
- `SeekInterface::seek(int $seconds)`: `POST PlayPointer {"playPointer":{"playQueueItemId": <current playNowId>, "position": seconds}}`. The unit is assumed to be seconds (the app passes an `int` from its progress bar). Verify it: milliseconds is possible.
- `ShuffleInterface` / `RepeatInterface`: `PUT` on the PlayQueue's `/relation/modify` with `{"random": …}` / `{"repeat": …}`. `RepeatMode::One` maps to `repeatCurrentItem` and `All` to `repeatAll`. Follow the link rather than hard-coding the path: the Moment's map only shows `/relation/playpointer` on the empty queue, so the modify link may appear only while something plays.
- **Modes in the listener:** on `PLAY_QUEUE_CHANGED` (and once at connect) `GET PlayQueue?offset=0&count=1` and fire `PlaybackModesUpdated` with `shuffle = random !== 'off'` and `repeat` mapped back. This replaces "ASE has no known way to read the current state" in `device-drivers.md` (for gated models).
- **Vote:** a new contract `VoteInterface { vote(VoteDirection $up): void; canVote(): bool }` with capability `vote`. It is not `LikeInterface`: a Deezer Flow vote steers the radio, it does not save to a library. The current queue item's `/relation/vote` link is used, so `canVote()` is false (and the API answers `422`) when the playing item has no vote link. The UI shows thumbs only while `now_playing` says the item is votable. The listener adds `now_playing.votable` from the current item's links.
- Item insert and move: switch `playNext()` and `moveInQueue()` to the item's own `/relation/insert` and `/relation/move` links when present, and keep the `?id=` form as the fallback. No new capability.

### B. Content on the speaker (#6, #7, #21 content notifications)

The Moment holds its own catalogue: Deezer (with the account on the speaker), its harvested copy of a DLNA server, the mood wheel (Gracenote moods matched against that DLNA library) and net radio favourites. This is **device-hosted browsing**. It is not the server-side `BrowsesExternalCatalogue` (Spotify): results are only playable on this speaker, and nothing is imported into the library.

- New contract `DeviceContentInterface`, capability `device_content`:

  ```php
  interface DeviceContentInterface
  {
      /** @return list<ContentNode> the root profiles: deezer, dlna, moodWheel, netRadio (only those the device lists) */
      public function contentRoots(): array;

      /** One page of a node's children, by an opaque node id (the device path relative to BeoContent/). */
      public function contentChildren(string $nodeId, int $offset = 0, int $count = 50): ContentPage;

      /** Play a node: instant replaces the queue, otherwise appends. */
      public function playContent(string $nodeId, bool $instant = true): void;
  }
  ```

  `ContentNode`: `id`, `kind` (`profile|list|artist|album|track|playlist|genre|station|mood|favoriteList`), `title`, `subtitle`, `image` (proxied, see CLAUDE.md artwork rule), `playable`, `browsable`, `service` (`deezer|dlna|moodWheel|netRadio|tuneIn`). `ContentPage`: `items`, `offset`, `total`, `revision`.
- Implementation `Ase\Services\ContentBrowser`: walks `_links` relations generically. The node id is the device path, validated to stay under `BeoContent/` (no host, no `..`), like the feature engine's `http_json` rule. Playing builds the `playQueueItem` from the node's own JSON, using the shape the queue's `supportedItems` names. The app sends the content object it browsed (`PlayQueueItem.from(content)`), so the first thing to capture is one real `playQueueItem` per kind (see the probe list).
- Paging: `offset`/`count` as the device gives them; `revision` is passed through so a client can drop a stale page. `CONTENT_*_CHANGED` notifications become a `DeviceContentChanged` event (MQTT `/content_changed`) and invalidate a short cache (60 s per node, Redis, `device:{id}:content:{hash}`).
- Mood wheel: root `moodWheel` lists the moods (`ring`, `mood.name`, Gracenote id). Playing a mood is `playContent()` on the mood node (`moodWheelItem` is a supported queue item). Every mood is empty until a DLNA server is selected and harvested (#12), so section D is a prerequisite for the mood wheel to work.
- REST (open like the other controls): `GET /api/devices/{id}/content`, `GET /api/devices/{id}/content/children?node=&offset=&count=`, `POST /api/devices/{id}/content/play {node, instant}`. MCP: extend the device tools with a `device_content` action. Web: a "On this speaker" browser on the device page (read `DESIGN.md` first).
- Relation to `streaming-services.md`: once probe 2 there (a `deezer` queue item plays with an account) passes on the Moment, its `deezer_playback` capability can be listed for the Moment through the same `ase_features` gate. Browsing Deezer through the speaker needs no server-side Deezer client.

### C. Streaming accounts and secure sessions (#8, #9, #10)

- `Ase\Security\SecureSession`, a port of the app's `Certificate` + `Sessions`:
  1. Generate an RSA-1024 keypair (as the app does; do not raise the key size before checking the device accepts it).
  2. `POST BeoSecurity/Sessions {"publicKey": "-----BEGIN PUBLIC KEY-----\n<base64 DER>-----END PUBLIC KEY-----\n"}` returns `{sessionId, sessionKeyAndIv}`.
  3. RSA-decrypt `base64(sessionKeyAndIv)` with OAEP (SHA-1, MGF1); bytes 0–15 are the AES-128 key and 16–31 the IV.
  4. Encrypt the secret with AES-128-CBC + PKCS#5 and base64 it (the app uses Android `Base64.DEFAULT`, i.e. with line breaks: check whether the device accepts unwrapped base64).
  5. One session per write; keys are never stored or logged. Use `phpseclib` or `openssl_*` (OAEP SHA-1 is OpenSSL's default `OPENSSL_PKCS1_OAEP_PADDING`).
- New contract `StreamingAccountsInterface`, capability `streaming_accounts`, **admin token** (like the network endpoints: a wrong write locks the speaker out of its service):
  - `streamingAccounts(): list<StreamingAccount>` gives `service`, `username`, `id`, `editable`; no secret is ever returned.
  - `setStreamingAccount(string $service, string $username, string $password)`: create (`POST credential?sessionId=`) or modify (`PUT <account modify link>?sessionId=`) with `{"account":{"service", "username", "password": <encrypted>}}`. The field name for the encrypted value is to verify: the app's `Account` model names it; capture it before building.
  - `removeStreamingAccount(string $service)`: `DELETE` on the account's delete link.
  - The services offered are those the device lists under `credentials` (`deezer`, `tuneIn`, `spotify`, `beoCloud` on the Moment). `spotify` and `beoCloud` are listed but the tablet never sets them: leave them out until someone checks what they do.
- `CREDENTIAL_CHANGED` refreshes the account list (event + MQTT).
- Wi-Fi (#10): `joinWifi()` with a passphrase goes through `SecureSession` and the `wireless/networks` create link, as the app's `NetworkSettingsProfile` does; without a passphrase it stays as it is. This sits behind `ase_features` key `secure_wifi` and is not a new capability.
- `ApiMapper` keeps treating `credentials` and `Sessions` as opaque. `config/features.php` already denies them in the feature engine.

### D. The speaker's DLNA server (#12)

Selecting ReMoment's own DLNA server (`dlna-server.md`) on the Moment makes the Moment harvest the ReMoment library, which in turn fills the mood wheel and the `dlnaProfile` browse lists.

- Contract `DeviceMediaServerInterface`, capability `device_media_server` (admin token: selecting starts a full library harvest on the speaker and on the server):
  - `mediaServers(): list<{id, name, available, selected}>`, plus `expertMode` and `browseForArtistImages`.
  - `selectMediaServer(string $id, bool $selected)`: `PUT` the server entry's modify link `{"dlnaSettings":{"selected":…}}`.
  - `harvest(string $service)`: `PUT harvestSettings {"harvestSettings":{"action":"harvest"}}` (body from the app; per service).
- `HARVEST_PROGRESS_INFORMATION` becomes a progress event (task tray, see `frontend/` task tray) and MQTT.
- Web: "Use ReMoment's library on this speaker" button that picks the server whose UDN matches ReMoment's own DLNA server.

### E. Settings (#11, #13–#16)

These are platform-neutral enough to be contracts, and fit `docs/api/device-settings.md`:

| Capability | Contract | Moment endpoints |
|---|---|---|
| `default_volume` | `DefaultVolumeInterface { getDefaultVolume(): VolumeSetting; setDefaultVolume(int) }` (range from `Speaker/Range`; the Moment is 20–50) | `Volume/Speaker/DefaultLevel` |
| `regional_settings` | `RegionalSettingsInterface` (country, region, language, time zone, date/time mode; `values` from `_capabilities`) | `regionalSettings/*` |
| `power_timeouts` | `PowerTimeoutsInterface` (idle timeout, play timeout; ranges from the device) | `powerManagement/{idleTimeout,playTimeout}` |
| `line_in_sensitivity` | `LineInSensitivityInterface` (`high\|medium\|low\|disabled`) | `lineInSettings` |

Each write reads back, as the existing settings do. Readable-only `BufferSetup` goes in the feature catalogue (F), not a contract.

### F. Device-specific extras through the feature catalogue (#16–#20)

These are ASE-only and rarely used, so they get no contracts and no endpoints. The ASE driver implements `ExposesFeaturesInterface` (the "PHP" layer of `device-features.md`, its first user) for the ones that need logic, and leaves plain fields to `AseIntrospector`:

| Feature key | Kind | Risk |
|---|---|---|
| `ase.linked_products` (borrow source + priority, IR reroute, integrate, remove) | action per product jid | `changes_state`; remove is `dangerous` |
| `ase.association` (list, add, remove associated JIDs) | action | `dangerous` |
| `ase.software_update` (mode; state = check/start) | select + action | `dangerous` |
| `ase.terms_acknowledgement` | action | `changes_state` |
| `ase.log_reporting` (automatic, debug, manual report) | toggles + action | `changes_state` |
| `ase.modules_information` | read | – |
| `ase.buffer_setup` | read | – |
| `ase.factory_reset` (configurationState, factoryReset) | action | `dangerous`, admin + confirm |

The `ExposesFeaturesInterface::features()` result is filtered through the same gate (`ase_features` keys `linked_products`, `association`, …), so the descriptors exist only on gated models.

### G. Listener

`Services/DeviceListener` adds the following, each ignored on an ungated model:

| Notification | Becomes |
|---|---|
| `PLAY_QUEUE_CHANGED` | re-read queue modes (A), refresh up-next cache |
| `CONTENT_DEEZER_CHANGED`, `CONTENT_DLNA_CHANGED`, `CONTENT_MOODWHEELITEM_CHANGED`, `CONTENT_NETRADIO_FAVORITELIST_CHANGED` | `DeviceContentChanged` |
| `CREDENTIAL_CHANGED` | `StreamingAccountsChanged` |
| `HARVEST_PROGRESS_INFORMATION` | `DeviceHarvestProgress` |
| `SOFTWARE_UPDATE_STATE`, `SOFTWARE_UPDATE_MODE_CHANGED` | log + feature cache refresh |
| `SYSTEM_PRODUCT_CHANGED`, `SOURCE_LIST_CHANGED` | refresh sources / linked products |
| `STREAMING_STATUS` | log first; meaning unknown |

Record a raw sample of each in this doc the first time it is seen (`curl -N http://{ip}:8080/BeoNotify/Notifications`).

## Phase 0 results (2026-12-03, read-only part)

Devices: **192.168.1.84** (a BeoSound Moment soundheart, with speakers) and **192.168.1.93** (the owner's second Moment, the same hardware, fw 2.2.29827, **no speakers**: the place to try playback writes without noise). Both answer the same API. Everything below is GET/OPTIONS only (`ase:map 192.168.1.84`, 134 endpoints, map kept outside the repo). Nothing was playing (`ActiveSources` empty, `Stream` features `PAUSE, PLAY, SKIP, STOP`), so the map is of an idle speaker whose queue holds 2 items.

| Question | Answer |
|---|---|
| Item links on a queue item | `/relation/delete` `./{id}`, `/relation/insert` `./?id={id}`, `/relation/move` `./{id}?id={movebeforeid}` (templated), and **`/relation/vote` on every item, also plain DLNA tracks from ReMoment** (`./?vote={voteaction}&playQueueListId=&playQueueItemId={id}`, `value.vote = up\|down`). So `vote` is not Deezer-only; what a vote does on a DLNA item is unknown. The `?id=` insert/move forms the driver uses are the ones the speaker advertises. |
| `/relation/modify` on the queue | **Absent**, with items in the queue. `GET PlayQueue` gives `{"playQueue":{…,"random":"off","repeat":"off","revision":101,"_links":{"/relation/playpointer":…}}}` and `Allow: GET`. So the plan's "PUT the queue's `/relation/modify`" has no link to follow on this firmware. Random/repeat must be set elsewhere (an unmapped path, or a PUT on `PlayPointer`) or cannot be set at all: **unanswered, needs a write probe.** Reading them works (`random`, `repeat`, `playNowId`, `revision`). `OPTIONS` is no help: every path under `PlayQueue/` answers the same `Allow`. |
| PlayPointer | `GET` answers `{"playPointer":{"playQueueItemId":"","position":0}}` (idle). So `position` is a field of the pointer. Unit still unknown. |
| `playQueueItem` shapes | A dlna track: `{"id":"plid-259","behaviour":"impulsive","track":{"id":"551","name":…,"artistName":…,"artist":[{"id","name","nameNormalized","dlna":{"id"},"image":[]}],"trackNumber":0,"genre":"","duration":0,"dlna":{"id":"551","url":"http://<server>/stream/892.flac"},"image":[…]}}`. A browsed track (`BeoContent/music/dlnaProfile/track/{id}`) has the same `track` plus `parentAlbum`, `moodWheelItem`, `mood`, `_links./relation/album`. `supportedItems`: `favoriteList` (netRadio), `favoriteListStation`, `artist`/`playList`/`track`/`album` (dlna, deezer), `station` (deezer, tuneIn), `moodWheelItem`. Still to capture: one `station`, `playList`, `moodWheelItem` item (needs a queue write). |
| Content profiles | `dlnaProfile` links `album`, `artist`, `genre`, `playlist` (`./playList/`), `track`; paging `offset`/`count`, `total`, `revision`, `_links.next`. `moodWheelProfile` links `moodwheelitem`: 100 moods (`id` `0-<gracenote id>`, `ring` `core`, `mood.name`). |
| Mood wheel | The 100 moods exist, but **every mood has 0 tracks** and the first 300 harvested tracks all have `mood.name ""`, `graceNote.id 0`. The speaker does not map our library to moods. Why is open: genre and year are also empty (below), and the Gracenote matching on the device may need a cloud service. |

**What the speaker holds from ReMoment (phase 5 input).** `BeoDevice/dlnaSettings` lists two servers: `jellyfin` (available, not selected) and `ReMoment` (our UDN, `selected: true`, `status: harvestDone`, `action: none`, editable `selected` and `action` with values `none|harvest|reset`); `expertMode: true`, `browseForArtistImages: true`. `harvestSettings` lists `account[]` for `deezer` (available, `none|harvest`) and `tuneIn` (unavailable, `none|harvest|reset`), each with a `/relation/modify` link. The harvest reached **604 artists, 902 albums, 3657 tracks** (our log of 12-01: 604 / 786 / 3675, so the library changed). Gaps: `playList` total **0** and `genre` total **0**; on the first 300 tracks `genre` and `releaseYear` are empty. The playlist gap is the one found in the call log: the speaker's `Search` for `playlistContainer` was answered 0 (fixed in b4e63ef4, not on production yet; it needs a deploy and then `action: harvest` on the ReMoment entry, a write). The genre and year gap is not explained: the harvest's own calls are in none of the logs: production has only `dlna-2026-12-01.log` and `-12-02.log` (no 12-03 file), and those hold only a browse session, no harvest. So the speaker's copy comes from a harvest made before logging was deployed (12-01 22:41). To see a harvest in the log: deploy b4e63ef4, then set `action: harvest` on the ReMoment entry (a write, phase 5) and read `dlna-*.log`.

### Phase 0 write probes (2026-12-03, all on .93, fw 2.2.29827; its queue, random and repeat were put back afterwards)

| Probe | Result |
|---|---|
| Add a queue item | `POST PlayQueue` with the driver's minimal body `{"playQueueItem":{"behaviour":"impulsive","track":{"dlna":{"url":…}}}}` → `200` and the whole queue (`plid-1`; the speaker keeps only the URL at first). A rich item (`artist`, `artistName`, `image`, `dlna.id`) → `400 CONVERSION_ERROR "An array was expected"`, as an object or in a one-element array: **keep the minimal body** (the driver already falls back to it). |
| PlayPointer jump | `POST PlayQueue/PlayPointer {"playPointer":{"playQueueItemId":"plid-1"}}` → `204`; `GET PlayQueue` then shows `playNowId: plid-1`, the source `music` is in use, the speaker fetched our stream and the notifications gave `NOW_PLAYING_STORED_MUSIC` (name, artist, album, genre read from the stream's own metadata: "R&B" arrived here although the harvest holds no genre) and `PROGRESS_INFORMATION`. `GET PlayPointer` keeps answering `position: 0`: **progress comes from the notification, not from the pointer.** **Works.** |
| Seek | `POST PlayPointer {"playPointer":{"playQueueItemId":"plid-1","position":30}}` → `204`, progress jumped to `position: 30` of `totalDuration: 238`. **The unit is seconds**, and the current item's id is required. Quirk: the very next tick read 20 and counted on from there (one sample); verify with another seek before building on exact positions. `seekSupported: true` is in `PROGRESS_INFORMATION`, so it is a per-stream flag. **Works.** |
| Shuffle / repeat | **`PUT` on the queue does not exist for these:** `PUT PlayQueue` with `{"random":…}` → `501`, with `{"playQueue":{…}}` or `?random=` → `400 Unknown parameter` (any body), `PUT PlayQueue/Random` and `…/PlayPointer` → `501`. **The old toggles do work:** `POST List/Shuffle {"toBeReleased":false}` flips `random` between `off` and `random`, and `POST List/Repeat` cycles `off` → `repeatAll` → `off` (**no `repeatCurrentItem`**). The result shows in `GET PlayQueue` (`random`, `repeat`, revision +1) although `GET List` lists no features. So the state can be **read** (as the plan wants) and **toggled** to a wanted value (read, then toggle if different); there is no direct set. `RepeatMode::One` is not available on the Moment. |
| Vote | `PUT PlayQueue/?vote=up&playQueueListId=&playQueueItemId=plid-1` (the link as advertised) → `200`, empty body, on a plain DLNA item. What it does on a DLNA item is unknown (no visible change). Only meaningful for Deezer Flow. |
| `BeoSecurity/Sessions` | `POST` with an RSA-1024 public key (PEM, `-----BEGIN PUBLIC KEY-----`, trailing newline) → `201 {"session":{"sessionId":"0","sessionKeyAndIv":"<172 base64 chars = 128 bytes>","_links":{"self":{"href":"./0"}}}}`. Works as the plan assumed; 128 bytes is one RSA-1024 block. The OAEP decrypt and the credential body are not tried (no credential write). |

Answered open questions: seek unit (**seconds**, with the item id); `/relation/modify` on the queue (**absent**, shuffle/repeat go through `List/Shuffle` and `List/Repeat`, readable from the queue). Still open: the encrypted-password field name and base64 wrapping, what `spotify`/`beoCloud` credentials do, whether Gracenote moods can work.

### DLNA settings on the speaker, verified by hand on .93 (2026-12-03; for phase 5)

- **Select a server:** `PUT BeoDevice/dlnaSettings/{server id, URL-encoded uuid%3a…}` with `{"dlnaSettings":{"selected":true}}` → `200`. Selecting one **deselects the other** (ReMoment went `selected:false`, `status:available`) and starts a scan: `harvestFullScanInProgress`.
- **Re-harvest the selected one:** the same URL with `{"dlnaSettings":{"action":"harvest"}}` → `200`, status `harvestRescanInProgress`, then `harvestDone` (ReMoment: 3.5 min for 3657 tracks; Jellyfin: still `harvestFullScanInProgress` after 17 min with 506 tracks). `{"server":{…}}` or a bare `{"action":…}` → `400 Illegal structure ... Key: dlnaSettings`. Editable `action` values `none|harvest|reset` are listed only for the server that offers them (ReMoment yes, Jellyfin only `selected`).
- **Who harvests:** a speaker also re-scans by itself when the server's update ID changes (a server restart or deploy), as .84 did.
- **Jellyfin is not better at it.** After 17 min its copy on .93 has 506 tracks, 157 albums, 108 artists, **no genres, no playlists, and no genre, year or mood on the first 300 tracks**, the same gaps as the copy of ReMoment. So the empty genre, year and mood are not caused by our DIDL: this firmware's harvest does not fill them from a DLNA server (the mood wheel, if it works at all, is not filled by harvesting; open: whether a later enrichment step does it, or a cloud service).

### Phase 2 results (2026-12-03)

Built: `Connectors/PlaybackModeControls` (`QueueJumpInterface`, `SeekInterface`, `ShuffleInterface`, `RepeatInterface` on the ASE music driver, so the existing REST routes, the player bar and the MCP tools offer them for every ASE music model), listener refresh of the modes on `PLAY_QUEUE_CHANGED` and at connect (`PlaybackModesUpdated`), `tests/Feature/AsePlaybackModesTest.php`. Run through the real driver against .93: shuffle on/no-op/off, repeat all, repeat-one refused with the speaker left at its value, seek on an idle queue refused, seek(45) while an item played (progress went to 45).

Findings that changed the plan:
- **Every shuffle or repeat toggle fires `PLAY_QUEUE_CHANGED {revision, playQueueId}`** (4 toggles, revisions 9 to 12), so the listener needs no polling.
- **The queue's `insert` and `move` links are destructive.** `POST PlayQueue?id=N` (the `/relation/insert` link) with a new item, and `POST PlayQueue/{plid}?id=N` (the `/relation/move` link, an empty POST) keep the new or moved item and **drop N and every item after it**: `[2,3,5,6]` + `?id=plid-3` gave `[2,new]`; `[2,7,8,9,10]` + move `plid-10?id=plid-8` gave `[2,7,10]`; `[2,7,10,11,12,13]` + move `plid-13?id=plid-11` gave `[2,7,10,13]`. `PUT` is `400 Unknown parameter`, `?movebeforeid=` is `404` (POST) or `400` (PUT). **The driver's `playNext()` and `moveInQueue()` used these forms** (marked "unverified") and would have cut the queue short on a Moment: they now append the new order and delete the old tail (`rewriteTail`, only verified operations, nothing lost when it fails halfway). Not tried on other models; if one has a working insert, use its link and drop the rewrite for it.
- `DELETE PlayQueue/{plid}` works (200), and `POST PlayQueue` appends with a fresh id (`plid-N`, never reused).
- **Vote is not built.** Its effect on a DLNA item is still unknown (the link answers 200 and nothing visible happens), so it waits for a Deezer Flow account to try it on, as the plan's rule says.

Consequences for the later phases: phase 2's "PUT `/relation/modify`" is replaced by read state from `GET PlayQueue`, toggle through the existing `List/*` posts; `RepeatMode::One` stays unsupported on the Moment; seek takes seconds.

## Phases

0. **Probe (read-only plus single deliberate writes, on the Moment).** Re-run `ase:map` while something plays, to see the PlayQueue item links (`/relation/modify`, `/relation/vote`, `/relation/move`, `/relation/insert`). Capture one `playQueueItem` per kind from a browse result. Test one PlayPointer jump and one seek (seconds or ms). Do one `random` and one `repeat` PUT. Do one `BeoSecurity/Sessions` POST (no credential write). Record the results here. Build nothing that depends on an unanswered item.
1. **Gate infrastructure:** `ase_features`, the `contains` rule in `HardwareFeatures`, `ase:feature` override command, `AseFeatureGate`, and tests (a listed model gets the feature, another does not, Sonos/Spotify unaffected, override wins, unknown key rejected). Queue jump, seek, shuffle and repeat are left out of the gate: all ASE music players have them.
2. **A: queue jump, seek, shuffle/repeat (+ listener modes), vote, link-based insert/move.** These are the biggest everyday wins and need no new UI beyond enabling existing controls.
3. **B: device content. SKIPPED (owner, 2026-12-03).** The speaker's DLNA copy is ReMoment's own library handed back and only serves the speaker itself (the tablet and the mood wheel); ReMoment already browses and plays the library with full metadata. Its net radio favourites are TuneIn, which is gone, and the mood wheel is probably dead (see the Gracenote note under open questions). Not built; `device_content` stays in `AseFeatureGate::FEATURES` unused and section B above is kept only as the design if it is ever wanted.
   ~~B: device content~~ (contract, browser, REST, MCP, web browser, notifications).
4. **C: secure session and streaming accounts, then secure Wi-Fi. SKIPPED/DEFERRED (owner, 2026-12-03):** Wi-Fi is skipped (ReMoment already has Wi-Fi settings, `docs/api/device-settings.md` Network), streaming accounts are deferred (TuneIn might still work, Deezer reportedly does; nothing to test them with).
5. **D: DLNA server selection and harvest. BUILT (2026-12-03).** Contract `device_media_server` (`DeviceMediaServerInterface`: `getMediaServers`, `selectMediaServer`, `harvestMediaServer`), `Ase\Connectors\MediaServerControls`, listed in `ase_features` of the Moment, `GET /devices/{id}/media-servers`, `PUT …/{server}` (`{selected:true}`), `POST …/{server}/harvest` (admin token), MCP `device_media_server` (ADMIN), `tests/Feature/AseMediaServerTest.php`, docs in `device-settings.md`. Which models have the endpoint (from the device maps): `dlnaSettings` is mapped on the Moment only; other models need `ase:feature {id} device_media_server --on` and a try. Phases 5, 6 and 7 are likely useful to other ASE devices too. Not built: a web UI, the `HARVEST_PROGRESS_INFORMATION` notification as an event. The genre/year/mood re-test still waits for a deploy and a re-harvest.
6. **E: settings contracts. BUILT (2026-12-03).** Contracts `DefaultVolumeInterface`, `RegionalSettingsInterface`, `PowerTimeoutsInterface`, `LineInSensitivityInterface` (`Ase\Connectors\DeviceSettingsControls`), listed under `ase_features` of the Moment; REST `GET`/`PUT` `/devices/{id}/default-volume|regional-settings|power-timeouts|line-in-sensitivity` (writes admin), the MCP `device_settings` tool, `tests/Feature/AseDeviceSettingsTest.php`, docs in `device-settings.md`. Write body shape verified on .93 by writing the current value back (language, idle/play timeout, line-in); the default volume is read-only on a Moment (no `_capabilities`), its write body is unverified. Essence and M3 map the same endpoints (not the V1, which has only regional settings, and not the converter): not listed until tried, use `ase:feature {id} {key} --on`. Not built: a web UI.
7. **F: feature catalogue extras.**
8. **Other models:** for each of Essence Mk2, M3 (`CA17`), M5 (`CA16`), V1 and the converter, `ase:feature {id} {key} --on` one feature at a time, run its test steps, then add it to that model's `ase_features` and record it in the matrix below.

Each phase ships with its docs (`docs/api/device-settings.md` or a new `docs/api/device-content.md`, `openapi.yaml` capabilities enum and endpoints, `docs/api/mcp.md`, `device-drivers.md` ASE section, `ase-api-map.md`), Pint, and tests using a fake `HttpConnector` with bodies taken from the recorded maps. Nothing in the tests talks to a device.

## Test matrix (fill in as verified)

Expectations come from the recorded maps; "?" = not mapped or unknown.

| Feature key | Moment | Essence Mk2 | M3 | M5 | V1 | Converter |
|---|---|---|---|---|---|---|
| `queue_jump`, `seek` (**not gated**: all ASE music players, per the owner) | works (probed 2026-12-03) | ? (PlayQueue present) | ? | ? | no (`PlayQueue` 500) | no (501) |
| `shuffle`, `repeat` | expected (`random`/`repeat` in PlayQueue) | ? (has `List` toggles) | ? | ? | no | no |
| `vote` | Deezer Flow only | ? | ? | ? | no | no |
| `device_content` | expected (deezer, dlna, moodWheel, netRadio) | ? deezer + netRadio | ? | ? (tuneIn) | dvb/stb only, out of scope | no |
| `streaming_accounts` | deezer, tuneIn (+ spotify, beoCloud listed) | ? deezer | ? | tuneIn_account | no credentials | no |
| `secure_wifi` | ? (wired-only Moment in the lab) | ? | ? | ? | no (read-only network) | ? |
| `device_media_server` | expected | ? | ? | ? | no | no |
| `default_volume` | expected | ? | ? | ? | no | no |
| `regional_settings`, `power_timeouts`, `line_in_sensitivity` | expected | ? | ? | ? | regional read-only | ? |
| F extras | expected | ? | ? | ? | partly | partly |

## Open questions

- **TODO (owner, 2026-12-03): check whether the BeoPlay V1 (`VideoPlayerDriver`) and the converter should get queue jump, seek, shuffle and repeat.** The owner expects the video driver to reuse the audio driver's objects. It does share traits (`ContentControls`, `MediaControls`, `VolumeControls`, ...) but not `PlayQueueControls`, and the maps say the endpoints are not there: V1 `PlayQueue` unmapped, `Stream` and `List` 500; converter `PlayQueue` 501. Until someone tries it on the V1 (`ase:map` while it plays, then the PlayPointer/seek probes of phase 0), the four are offered by the music driver only.
- (Answered, phase 0) Seek unit: seconds, with the current item's id.
- The encrypted-password field name and base64 line wrapping in the credential body.
- Whether `PlayQueue`'s `/relation/modify` exists on the Moment while playing (the map only saw an empty queue).
- What `spotify` and `beoCloud` credentials do on the Moment, and whether the Moment still reaches Deezer's and TuneIn's back ends at all in 2026: browsing may fail at the service, not at the speaker.
- **Mood wheel and Gracenote (owner's recollection, 2026-12-03, unverified):** the soundheart may no longer be able to reach Gracenote because of licences. Evidence so far fits: with ReMoment and with Jellyfin as the harvested server every track has `mood.name ""`, `graceNote.id 0`, no genre and no year, and all 100 moods have 0 tracks. The speaker's API (`modulesInformation`, `softwareUpdate`, `ase:map`) has no Gracenote status or licence field, so it can't be confirmed from here. If true, the speaker's mood wheel cannot work whatever the server does, and the tablet-side wheel has to use ReMoment's own analysis (arousal/valence, see `~/Code/MomentRestore/REPORT.md` section 13) instead of `moodWheelItem`.
- The mood wheel depends on Gracenote matching on the device; whether that still works offline or needs a B&O cloud service.
