# Unified client model (plan)

> **Status:** step 1 built (2026-11-25, server only, tests in `tests/Feature/Api/UnifiedClientTest.php`); step 2 built (2026-11-25, `tests/Feature/Api/PlayerClientTest.php`); step 4 is built for ReMomentBar; steps 3 and 5 are plans. The menu bar app and the node are now one app (see "One app: ReMomentBar with the bundled node"). Written 2026-11-23.

Today a thing that plays or captures audio for ReMoment is described in two unrelated ways. This plan makes one: **what a client can do is declared as roles and capabilities; `kind` is only a label.** The first user is the Mac menu bar app (`ReMomentBar`, repo `~/Code/ReMomentBar`, plan in its `PLAN-player.md`), the second the Raspberry Pi node's `player` role (workstream 18.4, [node-agent.md](node-agent.md)).

## Problem

| | Players ([players.md](../api/players.md)) | Nodes ([node-agent.md](node-agent.md)) |
|---|---|---|
| Registers at | `POST /api/players/register` | `POST /api/clients/register` |
| Approval | none (token only) | admin approves, then switches roles on |
| What it is | closed `kind`: `web`, `ios`, `esp32`, `retro` (`PlayerDevice::KINDS`, stored as the `player_kind` meta, display only) | `kind: node` plus `roles` (`ripper`, `line-in`, `player`, `sync-target`) with per-role `capabilities` |
| Capabilities | optional controls (`seek`, `queue`, `volume_control`, …) and `formats` | informational JSON per role (inputs, drive, engine) |
| Row | a `devices` row (driver `PlayerDriver`) | a `clients` row; no device |

Consequences:

- A new kind of client (a Mac, a Pi with a DAC) needs a server change to get a name that nothing depends on.
- A Pi that plays and also captures a line-in is two registrations with two tokens and two approval paths, or the `player` role stays unbuilt (it is declared and stored today, no jobs, no device).
- The one thing that does carry trust, an open input (line-in, ripper), is gated by roles; a player is not gated at all. The two meanings of "client" never meet.

## Design

### 1. A client declares roles; the server derives everything else

One vocabulary, the existing closed list in `App\Domain\Node\NodeRoles`:

| Role | Meaning | Gets |
|---|---|---|
| `player` | plays the server's own files | a `devices` row (driver `PlayerDriver`), the player protocol |
| `line-in` | captures an input and streams it to Icecast | `line_in.*` jobs |
| `ripper` | rips discs | `ripper.*` jobs |
| `sync-target` | holds an offline copy of the library | `sync.*` jobs |

`capabilities` stays per role and informational (never executed): for `player` it holds what is now the registration payload (`controls`: `seek`, `queue`, …; `formats`; `profile`); for `line-in` the inputs; and so on. The player optional list (`PlayerDevice::OPTIONAL`) moves under `capabilities.player.controls` unchanged.

A **Mac** declares `player` (and `line-in` if the user wants its audio input offered). A **Pi with a DAC and a USB turntable input** declares `player` and `line-in`. A **browser tab** declares `player`. An **ESP32 player** declares `player`.

### 2. A free `label`; `kind` stays closed

Reading the code showed two different things are called `kind`: `clients.kind` (`client` or `node`, a closed list that the node binary, `AuthenticatesNode` and the job code key off) and the player's display label (the `player_kind` meta: `web`, `ios`, `esp32`, `retro`). Only the second should become free. So:

- `clients.kind` **stays** `client` or `node` and keeps its meaning (a node runs jobs for gated roles). Not touched.
- A new `clients.label` (string, max 20, `^[a-z0-9-]{1,20}$`, nullable) is the free display label ("mac", "pi", "browser", "phone"): icon and wording only, nothing branches on it, unknown values are accepted. For a player it replaces `player_kind`.
- A client that declares a **gated** role (`line-in`, `ripper`, `sync-target`) must register as `kind: node` (`hardware_id` required, as today). A client that declares only `player` is `kind: client`. So a Mac with only the player is a `client`, and becomes a `node` the day it also offers line-in. No new "agent" field is needed.

### 3. One registration, one approval model

New clients register at `POST /api/clients/register` (existing flow: pairing code, approval, `api_token`) and declare `roles` and `capabilities` (step 1, built). Trust follows the role, not the client type:

- **Open roles (`player`)** need no admin. A client that declares only open roles is **approved at once** (setting `clients.auto_approve_players`, default on; off means the admin approves it like any client), so it has its token and its device straight away. A player today needs no admin either, so this adds no new exposure.
- **Gated roles (`line-in`, `ripper`, `sync-target`)** stay declared until the admin switches them on (`enabled_roles`, unchanged), and need `kind: node`. A node that declares `player` as well gets its device when the admin switches `player` on.
- The pairing code and the approval screen show the roles and what each unlocks.

### 4. The `player` role creates the device

When `player` becomes active for a client (at registration for an auto-approved client, at approval or role switch for a node) the server **provisions** a `devices` row of the existing player kind (driver `PlayerDriver`, as `PlayerDevice::register` makes it today) and links it to the client. From then on the player routes ([players.md](../api/players.md): `commands`, `state`) work unchanged, with the client's `api_token` in the URL.

Tokens are **not merged**. The two schemes stay: players keep their hashed `player_token` meta (many tokens per device, for `adopt_device_id`), clients keep the plaintext `api_token`. `PlayerDevice::findByToken()` accepts both: the hashed meta first, else a client whose `api_token` matches, whose `player` role is active and which has a linked device. One credential then serves `/api/clients/{token}/…` and `/api/players/{token}/…`, and nothing else in the player code changes, since every player route already resolves its device through `findByToken`.

Existing players are **not migrated and `/api/players/register` is not touched** in this plan: they keep working as they are (hashed token, `player_kind` meta). Whether they ever become `clients` rows is a later, optional step (see Steps); nothing here needs it.

### 5. Compatibility

- `POST /api/players/register`, `GET /api/players` and the player routes are unchanged; the browser player, the iOS app and the ESP32 need no change.
- `GET /api/players` shows `label` as `kind` for a device that has a client, else the `player_kind` meta.
- OpenAPI: the register response for an approved player client and the status answer gain the player fields (`device_id`, `command_topic`, `last_command_id`, `mqtt`), the same as the player register response.
- The iOS `Models.swift` must decode an unknown label as a generic one (check this first: a Swift enum with no default would fail), since `kind` in `GET /api/players` can now be any label.
- `NodeRoles::KINDS` and the node binary are untouched.

## Open points

1. **Auto-approval.** A player-only client is approved without the admin, like a player today. `clients.auto_approve_players` turns it off. Open: also cap how many players one IP may register per hour (nothing limits this today, and the housekeeping only hides, never deletes)?
2. **Tokens stay two schemes.** The plaintext `api_token` is a known weakness ([node-agent.md](node-agent.md), token note); fixing that (hash it) is its own change, not part of this plan.
3. **Mac `line-in`**: see the next section.
4. **`sync-target` and `player` on one node** (an offline library the node plays from) needs its own plan ([node-agent.md](node-agent.md), 18.4).

## Line-in on a Mac (and Bluetooth)

Wanted: the Mac menu bar app declares `line-in` and offers its inputs as a source, like a Pi node ([line-in.md](line-in.md)). The server side is the same: the role is gated, a `line_in.start { mount }` job is fetched over REST with the client's token, the audio goes to Icecast `linein-{id}.mp3`, and the server tells the speaker to play it. Only the capture and encode half is new, in Swift.

| Source on the Mac | How | Notes |
|---|---|---|
| Line-in, USB audio, built-in mic | `AVAudioEngine` input node or `AVCaptureDevice`, device chosen in the app's own settings (never from a job, same rule as the node) | needs the microphone permission (`NSMicrophoneUsageDescription` in the app's Info.plist, which `build-app.sh` does not write yet) |
| System audio (anything the Mac plays, including **AirPlay received from an iPhone**) | ScreenCaptureKit audio-only capture, macOS 13+, no driver | needs the Screen Recording permission; the Mac's AirPlay Receiver (System Settings, macOS 12+) turns "a phone plays to the Mac" into "a source the Mac streams on" |
| **Bluetooth** | see below | |

**Bluetooth.** As far as known, macOS has no public way to be an A2DP *sink* (a phone cannot pair to the Mac and play into it as with a Bluetooth speaker); a Bluetooth headset's microphone shows up as an ordinary input, but at call quality (HFP). So for Bluetooth audio from a phone the options are, in order: AirPlay Receiver plus system audio capture (works with iPhones only, needs no Bluetooth), a Pi node with BlueZ as an A2DP sink feeding the node's existing `line-in` (the proper route; needs its own spike on the node), or a third-party virtual audio driver (not shipped by us). Unverified: confirm the A2DP point on a current macOS in the spike below.

**Encoding.** Icecast takes MP3, AAC (ADTS) and Ogg. macOS encodes AAC itself (AudioToolbox), but not MP3, and not every renderer plays AAC (the Philips MCi900 does not, see [philips-streamium.md](philips-streamium.md)). Options: shell out to an installed `ffmpeg` (as the node does; simple, an install dependency), or push AAC and let the server's relay convert it to MP3 for renderers that need it ([radio-relay.md](radio-relay.md)). Recommend the first for v1, with the second as the follow-up to avoid the dependency.

**Spike first (half a day, no server change).** Capture the default input and system audio to an Icecast mount with `ffmpeg -f avfoundation` by hand, play it on one speaker, and measure latency and the permission prompts. Also check what a paired phone can and cannot do over Bluetooth to the Mac. Go or no go on the results.

**Order.** The `player` role first (plan in `ReMomentBar/PLAN-player.md`), then the spike, then the `line-in` role in the app: job fetch, supervisor, input picker, permission handling, status in the heartbeat.

## Step 1 in detail (server only, nodes unchanged)

Goal: any client can declare `roles`, `capabilities` and a `label` at registration; nothing changes for existing clients, nodes or players. No new endpoint, no change to approval or to the player routes.

**Migration** (`2026_11_25_…_add_label_to_clients_table`): `clients.label` string(20) nullable. No data change.

**`App\Domain\Node\NodeRoles`**: add `OPEN_ROLES = ['player']`, `gated()` (the rest) and `LABEL_PATTERN`; `normalizeLabel(?string): ?string` (lower-case, pattern or null).

**`ClientController::register`** (today roles and capabilities are honoured only for `kind: node`, `ClientController.php:45`):
- validate `label` (`nullable|string|max:20|regex`); keep `kind in client,node`;
- accept `roles` and `capabilities` for every kind; for `kind: client` any gated role is `422 role_requires_node` ("register as kind node to offer line-in"), so the job code never sees a non-node with a gated role;
- store `roles`, `capabilities` and `label` for every client; set `enabled_roles` to the declared **open** roles at creation (`player`), and on re-registration to the old enabled roles within the declared ones **plus** the declared open roles (a dropped role is removed, as for nodes now);
- `kind_mismatch` and `hardware_id_required` behave as today; the response is unchanged except for `label`.

**`ClientController::status`**: add `roles` (the active ones) and `label` to the approved answer for every client, not only nodes (additive; the node keys `kind`, `client_id` stay). `devices` and the approval step are untouched.

**`ClientAdmin::approve` / `update`** (`ClientAdmin.php:39`, `:70`): they set `enabled_roles` to `null` for a non-node, which would drop the auto-enabled `player`. Change to: keep the open roles for everyone, gated roles only for nodes (as now).

**Admin UI** (`client-manager.blade.php`, role badges at line 182 sit under `isNode()`): show the label and the role badges for any client that declared roles; the role switches stay node-only (a client has only the open role, always on).

**Docs and contract**: `docs/api/client-devices.md` (register fields `label`, `roles`, `capabilities`; the status answer), `docs/architecture/client-devices.md` (column), `docs/api/openapi.yaml` (`ClientRegistration`, status), `node-agent.md` (decision "kind is separate from type" gets a pointer here).

**Tests** (`tests/Feature/Api/ClientApiTest.php` and `NodeClientTest.php` style, SQLite): a client with `roles: ["player"]` and a label registers (201) and has `enabled_roles = ["player"]`; `roles: ["line-in"]` with `kind: client` is `422 role_requires_node`; a node still declares gated roles and gets none enabled; re-registration keeps `player` and drops a role no longer declared; an unknown label shape is `422` and a new unknown value like `mac` is stored; the status answer carries `roles` and `label` for a plain client; approve and edit keep `player`; every existing test stays green.

**Not in step 1** (so the step stays safe): the `player` role creating the device, approval-free player-only clients, merging `player_token` and `api_token`, `/api/players/register` as a wrapper. Those are step 2. After step 1 the Mac app can already send `roles: ["player"]` and `label: "mac"` to `/api/clients/register`, but keeps using `/api/players/register` until step 2 links the two.

**Built as planned**, with two decisions made while building: a node's declared `player` is **not** auto-enabled yet (nodes stay exactly as before; that is step 2), and a registration that sends `roles: []` explicitly clears the roles while one that leaves `roles` out leaves them alone.

**Risk**: low. All changes are additive; the only behaviour change is that a non-node client's `roles` and `enabled_roles` are no longer discarded.

## Step 2 in detail (server only)

Goal: a client that declares `roles: ["player"]` gets a player device and a token that works on the player routes, with no second registration. Nothing existing changes.

**Registration** (`ClientController::register`, `ClientAdmin`): accept an optional `name` (the device and client name, max 255; the admin can rename) and, for the player role, `capabilities.player` = `{ controls: [...], formats: [...], profile: "mp3-lo" }` (same meaning and defaults as the player register call; unknown controls and profiles are dropped). A new client whose declared roles are all open and non-empty, with the setting on, is approved in the same request through `ClientAdmin::approve` (type `single`, no assigned devices) and the `201` answer then also carries `api_token` and the player fields below. Re-registering with a known `hardware_id` returns the same client and device (a stable `hardware_id` is how a reinstall finds its device again; `adopt_by_name` is not needed on this path).

**`App\Domain\Players\PlayerClients`** (new):
- `provision(Client): ?Device`: when `player` is active and no device is linked, create the player device (reusing the creation code of `PlayerDevice::register`, extracted into one method both use), set its meta from `capabilities.player` and the label (`player_kind` is also set, so `PlayerDevice::kind()` and the housekeeping keep working), link it with the device meta `player_client_id`. When a device is linked, refresh the name and capabilities (a re-registration). Idempotent.
- `deviceFor(Client): ?Device` and `clientFor(Device)` through that meta; `answer(Client): array` builds `device_id`, `command_topic`, `last_command_id`, `mqtt` (host, port, ws_port) exactly as `PlayerController::register` does today (that response is moved into a shared method).
- `unlink(Client)`: removes the link when the client is deleted (the device stays and is hidden by the housekeeping when silent, as any old player; its history stays).

**Where it is called**: `register` (auto-approved client), `ClientAdmin::approve` and `ClientAdmin::update` (a node whose admin ticked `player`), and `ClientAdmin::delete` (`unlink`). A client that loses `player` (re-registers without it) keeps its device but the token stops working on the player routes (`findByToken` needs the active role).

**Token lookup**: `PlayerDevice::findByToken()` as described above. `PlayerController::device($token)` and every other lookup keep calling it.

**`status`** (`/api/clients/status/{registrationToken}`): an approved player client gets the same player fields as the register answer, so a client that waited for approval (setting off) finds its device there.

**Setting**: `clients.auto_approve_players` (bool, default on), in `config/clients.php` and the settings page next to the client list. A plain client that declared nothing is unchanged and still pending.

**Not touched**: `/api/players/register`, the hashed `player_token` meta, `PlayerDriver`, the player housekeeping query (it sees these devices like any other player), the node binary.

**Tests** (`tests/Feature/Api/PlayerClientTest.php`, SQLite, reusing `PlayerApiTest` helpers): registering with `roles: ["player"]` and `capabilities.player` answers `201` with an `api_token` and `device_id`, and creates one device whose `capabilities`, `formats` and `profile` match; the same `api_token` works for `PUT /api/players/{token}/state` and `GET /api/players/{token}/commands`, and its commands reach the device; a second registration with the same `hardware_id` returns the same client and device; with `clients.auto_approve_players` off the client is pending and has no device until approved, then `status` carries the player fields; a gated role without `kind: node` is still `422`; a node that declares `player` gets no device until the admin ticks it; a client that drops `player` can no longer use the player routes (404) and its device stays; deleting the client keeps the device; the legacy `/api/players/register` and all existing player tests stay green; `GET /api/players` shows the label as `kind`; a device that has no client is unchanged.

**Docs**: `players.md` (a section "Registering as a client"), `client-devices.md` (register `name`, `capabilities.player`, the `201` answer, the status answer), `openapi.yaml`, the settings doc, and this file.

**Built as planned**, with these decisions: the setting is the env/config `CLIENTS_AUTO_APPROVE_PLAYERS` (`config/clients.php`), not a settings-page toggle; the per-IP registration cap stays open; `GET /api/players` takes the label from the `player_kind` meta, which provisioning sets from the label, so no extra lookup was needed.

**Risk**: low to medium. The new path is additive and the old one is untouched; the one change to an existing function is `findByToken`'s fallback (a query on `clients.api_token`, indexed by its unique constraint) and the extraction of the device creation into a shared method, which `PlayerApiTest` and `PlayerHousekeepingTest` cover.

## Steps

1. **Built (2026-11-25):** any client declares `roles`, `capabilities` and a `label`; `kind` stays `client`/`node`; gated roles need a node.
2. **Built (2026-11-25):** the `player` role provisions a device, auto-approval for player-only clients, one token on both route families.
3. Optional, later: move existing players to client rows (so they get labels and roles in the admin UI), and make `/api/players/register` a wrapper. Only worth doing if the old path becomes a burden.
4. **Built for ReMomentBar (2026-11-25, checked against a fake server only):** `ReMomentBar` registers at `/api/clients/register` with a random `hardware_id` kept in its settings, `roles: ["player"]`, `label: "mac"` and `capabilities.player`, and uses the returned `api_token` for the player routes; check iOS decoding of unknown labels first.
5. Node: build the `player` role (18.4) on the player protocol.

Until step 2 is done, ReMomentBar sends `kind: "ios"` to `/api/players/register` and works with the server as it is.

## One app: ReMomentBar with the bundled node

Built 2026-11-24. The menu bar app (`~/Code/ReMomentBar`) and the Go node are one install with one identity.

- **One client.** The app registers at `POST /api/clients/register` as `kind: "node"`, `label: "mac"`, `roles: ["player"]` plus `"line-in"` when an input is chosen, and `capabilities.player` / `capabilities["line-in"].inputs`. Its bundled node (`Contents/MacOS/remoment-node`, built by `build-app.sh` from this repo's `node/`, universal arm64 + x86_64) is started by the app with a config file the app writes (`capabilities_extra` in `node/config.go` is how the app hands the node the player capabilities), using **the same `hardware_id`**, so the two registrations are one client row and never overwrite each other's roles or capabilities.
- **One approval.** A node waits for the admin. Approving it (Settings › Clients) also switches its `player` role on: `ClientAdmin::enabledRoles` now enables the open role for nodes as for plain clients, so the Mac's player device appears with the approval and the admin only ticks gated roles (`line-in`). The popover shows "Waiting for approval" with the pairing code meanwhile.
- **Without the helper** (no Go or no server checkout at build time) the app registers as a plain client with the player role, approved at once, as before.
- **Line-in on the Mac.** The node builds an AVFoundation ffmpeg input (`node/linein.go`); the app lists the audio inputs (`AVCaptureDevice`), the user picks one, the app asks for the microphone and registers again with the new roles. Needs `ffmpeg` (Homebrew) on the Mac. The ripper stays Linux only.
- **Lifecycle.** The app supervises the helper (restart with backoff; exit status 2 deletes its token and registers again), stops it on Quit, and kills a helper left by a killed app at the next start (pid file).
- **Checked** against the local dev server (pending, approve, device online, node heartbeat, playback, stale helper cleanup) and with unit tests. **Not checked:** the line-in capture itself (the dev Icecast is not published on the host), the microphone prompt, Quit stopping the helper, and the popover on screen.

## The node panel on the device page

Built 2026-11-24. A device that is the player of a node (the client that made it, found through the `player_client_id` meta: `PlayerClients::clientFor`) shows a **Node** panel on `/devices/{id}` (Livewire `NodePanel`, `resources/views/livewire/node-panel.blade.php`, refreshed every 5 s). Any other device, and a legacy player without a client, shows nothing.

- **Header:** the node's name, online (last heartbeat within `alerts.node_offline_seconds`) or offline, its label (`mac`, `pi`), every declared role with `(off)` for the ones the admin has not switched on, last seen, uptime and free disk from the heartbeat.
- **CD ripper** (role on, profile with `rip_upload`): the collection page's rip card for this node only (`<livewire:rip-disc :node-id>`): check the disc, choose the MusicBrainz release, follow the rip, cancel. Starting and cancelling need the admin login.
- **Line-in** (role on): the input the node reports, live state and listeners (Icecast), the error the node reports (for example a denied microphone), where it plays now, a picker of the other devices with `stream_url` (never the node's own player, which would feed back) with "Play on this device" (the open `POST /api/devices/{id}/line-in`), and "Stop line-in" for the admin (`LineIns::stop`).
- **CD player** (role on, node can play): the disc state, its track list with lengths, a device picker with Play per track, "Check the disc" and "Stop CD" (admin); see [node-ripper.md](node-ripper.md#cd-player). Never run against a drive.

Tests: `tests/Feature/NodePanelTest.php`.
