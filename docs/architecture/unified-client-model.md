# Unified client model (plan)

> **Status:** step 1 built (2026-11-25, server only, tests in `tests/Feature/Api/UnifiedClientTest.php`); steps 2 to 5 are plans. Written 2026-11-23.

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

All clients register at `POST /api/clients/register` (existing flow: pairing code, approval, `api_token`). A new, optional `roles` + `capabilities` pair is accepted from every client, not only nodes. The `player_token` and `api_token` become one token per client.

Trust follows the role, not the client type:

- **Open roles (`player` only)** are enabled on registration, as players are today. A player with no other role needs no approval and shows up at once, so the web `/player`, the iOS app and the ESP32 keep working without a pairing step.
- **Gated roles (`line-in`, `ripper`, `sync-target`)** stay declared until the admin switches them on (`enabled_roles`, unchanged). A client that declares both gets its `player` device at once and waits for the rest.
- The pairing code and the approval screen show the roles and what each unlocks.

### 4. The `player` role creates the device

Enabling `player` creates (or re-links on re-registration) the `devices` row, exactly as `PlayerDevice::register` does now. The player endpoints (`commands`, `state`) keep their paths and behaviour ([players.md](../api/players.md)); the token in the URL is the client's `api_token`. The Pi node therefore needs no new protocol for `player`: it speaks the player protocol next to its job REST calls.

Existing players are migrated, not re-registered: each `player_token` meta becomes a `clients` row (`label` from `player_kind`, `kind: client`, `roles: ["player"]`, `enabled_roles: ["player"]`, no approval step) and the old token keeps working (accepted as an alias of the client's token) until the client sends its first request with the new one. `adopt_device_id` and `adopt_by_name` keep their meaning: they attach a new client to an existing player device.

### 5. Compatibility

- `POST /api/players/register` stays as a thin wrapper that registers a client with `roles: ["player"]` and returns the same response. No client app changes for the old kinds.
- `GET /api/players` and `GET /api/devices` are unchanged; the device gains `roles` and `capabilities` fields (additive).
- OpenAPI: `ClientRegistration` gets `roles` and `capabilities`; the player register call's `kind` (`web`, `ios`, …) becomes the free `label`. The iOS `Models.swift` must decode an unknown label as a generic one (check this first: a Swift enum with no default would fail).
- `NodeRoles::KNOWN` is unchanged, so the node binary and its tests are untouched.

## Open points

1. **Is `player` really approval-free?** A browser player today needs no admin. Keeping that means any LAN client can add a device to the list; that is already true. Alternative: approval for non-browser kinds only, which brings the `kind` check back, so not recommended.
2. **Token merge.** Players use a hashed `player_token` meta, clients a plaintext `api_token`. The merge picks one scheme (hashed, with the plaintext column kept only for the existing client routes); see the token note in [node-agent.md](node-agent.md#2-registration-and-roles).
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

## Steps

1. Server (detailed above): accept `roles`/`capabilities` on `POST /api/clients/register` for every client; the free `label` (`kind` stays `client`/`node`); tests. Nodes unchanged.
2. Server: `player` role creates the device; `/api/players/register` becomes the wrapper; migration of existing player tokens; tests (browser, iOS, adopt-by-name stay green).
3. OpenAPI, `players.md`, `client-devices.md`, `node-agent.md`, `CLAUDE.md` updated; approval UI shows roles.
4. Clients: `ReMomentBar` registers with `roles: ["player"]`, `label: "mac"` (no server change needed for the label after step 1); check iOS decoding of unknown labels.
5. Node: build the `player` role (18.4) on the player protocol.

Until step 1 is done, ReMomentBar sends `kind: "ios"` and works with the server as it is.
