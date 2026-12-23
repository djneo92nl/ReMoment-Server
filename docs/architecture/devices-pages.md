# Devices pages upgrade (design)

Status: **built 2026-11-26** (steps 1 to 9; see "Built" at the end), **nothing verified on real hardware**. Designed 2026-11-25. Goal: make a device's technical state visible and reachable from the REST API, MQTT and MCP, not only from `/settings/developer`, and make the fleet readable at a glance.

## What exists today (checked in the code)

| Surface | State |
|---|---|
| `/devices` | Card grid (`device-card`), playing devices first (two share a row from 1440px, an odd one spans two thirds), hidden toggle. No sort, filter, grouping (rooms exist now), table view or health summary. |
| `/devices/{id}` | Now-playing card, queue, history, sources, node panel, "Details" (IP, driver, last seen, MQTT topic). **Everything technical is behind "More details"**: capabilities as badges, raw meta rows, the cache card. |
| `/settings/developer` › Devices | `DeviceInspector` (admin): raw driver calls with the exception text, `CallTimings` (last 30 calls, **cache only, only calls made from that page**). |
| `ListenerStatus` (cache) | state, since, reason, pid, ip, failures, retry_at, last_error. Shown only on `/settings/health` and in `GET /api/admin/health`. IP changes are a fleet-wide list of 50. |
| Alerts | `device.offline`, `listener.down`, `node.offline` exist (`AlertChecks`). Not shown on the device page. |
| REST | `GET /api/devices`, `/devices/{id}` are playback shaped: state, `last_seen`, capabilities, battery, multiroom, room. **No listener state, no latency, no history of state, no meta, no per-capability reason.** |
| History of state | **None.** `DeviceCache` keys expire after 3600 s; `live-updates.md` admits an expired state key sends no `unreachable`. There is no way to ask "how often did the V1 drop last week". |

The two gaps behind most of the ideas below: **no persisted device event log** and **no technical read API**.

## 1. Foundation: the device event log

One small table `device_events` (`device_id`, `kind`, `data` json, `created_at`; index on `device_id, created_at`). Written on **transitions only**, never per heartbeat, so it is cheap on a Pi 2/3.

| kind | written by | data |
|---|---|---|
| `state` | `DeviceStateChanged` listener | `from`, `to` |
| `listener` | `ListenerStatus::transition()` | `state`, `reason`, `failures`, `exit_code` |
| `listener_error` | `ListenerStatus::error()` (de-duplicated per message per 10 min) | `message` |
| `ip_change` | `recordIpChange()` | `from`, `to` |
| `stale` | new stale detector (below) | `silent_for` |
| `command` | only failures and slow calls (> 2 s) of driver calls | `action`, `ms`, `error`, `source` (`api`, `mcp`, `web`, `scene`) |
| `alert` | `Alerts::raise/resolve` for device kinds | `kind`, `resolved` |

- Pruned by a gated scheduled task (`device-events:prune`): 30 days and at most 2000 rows per device. Works on MariaDB and SQLite.
- From it, derived and never stored: **uptime % (24 h / 7 d)**, **flap count**, **mean time to recover**, **last unreachable**.
- **Stale detector** (fixes the known gap): the same scheduled task notices a device with a running listener whose state key expired or whose last event is older than N minutes, writes `stale`, and publishes `unreachable` so MQTT and the UI finally agree.
- `expected_offline` flag on the device (device lab has intentional off devices: V1 stays in standby, Moment/converter off). Such a device is left out of fleet health, uptime and `device.offline` alerts. Cheap, and it stops a permanently red dashboard.

## 2. Page: `/devices/{id}/technical`

Linked from "More details" (replaced by a link) and the "More actions" menu. Read-only parts are open (like the rest of `/devices`); controls need the admin login (Auth Model unchanged, nothing per-user).

Sections, one scrolling page with a sticky anchor row (no tab framework, Livewire + Alpine glue only, `x-card`/`x-settings-group` per DESIGN.md):

1. **Health strip**: state, listener state + since, last event age, 24 h uptime, flaps, p50/p95 latency, battery. One verdict line ("Healthy", "Listener retrying (3rd failure, next try in 40 s)", "Silent for 12 min").
2. **Why is it offline?** (reachability ladder, run on demand, also on unreachable devices automatically): TCP connect to the driver's known port(s) → HTTP/driver handshake → listener alive → events flowing → last command succeeded. Stops at the first failing rung and says what it means ("Answers on 8080, listener has exited with code 1: restart it"). Each driver exposes its ports/probe through a small `DiagnosableInterface` (optional; the generic TCP rung works for all).
3. **Connection**: IP, UUID, **IP history of this device** (from `ip_change`), "Find again" (re-discovery by UUID, updates the IP, feeds the discovery inbox), duplicate warnings (same UUID twice, same IP on two devices), hint to set a DHCP reservation when the IP changed more than once.
4. **Timeline**: the event log, filter by kind, newest first, live-updated through the existing MQTT refresh. A 7-day strip of state colours above it (one bar per hour) shows flapping at a glance.
5. **Capabilities, explained**: every capability with its **reason** (driver contract implemented, model override in `config/devices.php`, routing from a sub device, hardware flag) and a badge when it is **unverified on hardware** or has a verdict from `CapabilityProfile` (CLAUDE.md asks to say this). Replaces the flat badge list.
6. **Driver lint**: stored `device_driver` class exists, matches the model in `DeviceModels`, implements the contracts the capabilities claim. (The repair migration `repair_stripped_device_drivers` shows this has gone wrong before.)
7. **Live state**: the cache keys of this device (`state`, `now_playing`, `volume`, `modes`, `battery`, `multiroom`) with value, age and TTL, formatted JSON, copy button. Absorbs `DeviceCacheCard`.
8. **Latency**: sparkline of the last 30 calls from **every** caller (move `CallTimings` recording to the driver-call boundary of `DeviceRouting`/the action layer, not only the dev page); failures marked.
9. **Meta and raw**: `device_meta` table with source (discovery, user, driver), copy as JSON, "Copy as support snippet" (id, driver, model, versions, last errors, redacted).
10. **Use this device** (the API made visible): the exact REST URLs, the MQTT topics (`remoment/player/{id}/…`), the MCP tool names, the Home Assistant entity id and a copy-as-curl for list, detail, volume, status and events. This is the "expose the API" part on the page itself; it is generated from route names so it cannot drift.
11. **Actions (admin)**: restart listener, re-read sources and capabilities, run the ladder, clear this device's cache, GET-only request console against the device's own API (allow-list: the device's IP only, GET only, as in the device lab rule; the response and latency shown), simulate state (existing tool, linked).

## 3. Page: `/devices` upgrades

- **Health summary strip**: "9 devices · 7 online · 1 retrying · 1 unreachable · 2 expected off", each number a filter. One line, not a banner.
- **View toggle: Cards | Table.** Table is the technical view: name, brand/model, IP, driver, state, listener, last event age, latency, uptime 24 h, battery, room, capabilities count, a problem badge. Sortable columns, density like `settings-row`. Choice kept in a cookie (like the pinned player device).
- **Filter and search**: text, brand, state, room, capability, "only with problems". **Group by room** (rooms just landed; ungrouped last).
- **Bulk actions** (admin for the destructive ones): standby all in a room, pause everything, hide, restart listeners of selected, assign room.
- **Capability matrix** (`/devices/matrix`): devices × capabilities grid with the unverified/verified marks. Answers "which of my devices can do X" and "what is missing on this one" in one look; a second use is comparing two models of one family.
- **Fleet timeline** (`/devices/events`, also a tab on health): the event log across all devices; the quickest way to see that three devices dropped at 03:12 (router rebooted).

## 4. REST API (the technical read model)

Open read, like `GET /api/devices`; admin where a response can leak internals or acts on a device. All in `openapi.yaml` and `docs/api/devices-technical.md`.

| Endpoint | Auth | Returns |
|---|---|---|
| `GET /api/devices/{id}/status` | open | the health strip: `state`, `listener {state, since, failures, retry_at}`, `last_event_at`, `uptime {h24, d7}`, `flaps_24h`, `latency_ms {p50, p95}`, `expected_offline`, `problem` (null or `{code, message}`), battery |
| `GET /api/devices/health` | open | fleet summary: counts per state, `problems[]` (device id, code, message), one `ok` flag. Same shape idea as `/admin/health` devices block, for apps and dashboards without a token |
| `GET /api/devices/{id}/events?kinds=&since=&limit=&cursor=` | open | the timeline, cursor paged (same cursor style as history) |
| `GET /api/devices/{id}/capabilities` | open | `[{name, reason, verified: true/false/null, probe}]`; the existing `capabilities` string list stays on list/detail unchanged |
| `GET /api/devices?include=status` | open | adds `status` to each list item (one call for a table view; default shape unchanged, so old apps keep working) |
| `GET /api/admin/devices/{id}/diagnostics` | admin | everything on the technical page: meta with source, cache keys with TTL, driver lint, ports, last errors, timings, ip history |
| `POST /api/admin/devices/{id}/diagnose` | admin | runs the reachability ladder, returns each rung with `ok`, `ms`, `detail` |
| `POST /api/admin/devices/{id}/listener/restart` | admin | uses `ListenerStatus::requestRestart()`; `202` |
| `POST /api/admin/devices/{id}/refresh` | admin | re-read sources, capabilities and info |
| `POST /api/admin/devices/{id}/rediscover` | admin | find by UUID, update the IP |
| `PUT /api/admin/devices/{id}` | admin | existing; gains `expected_offline` |
| `GET /api/admin/devices/export` | admin | devices, meta, links, rooms as one JSON (move to a new server; pairs with backups) |

Errors follow the existing envelope (`422 not_available_in_profile` where it applies, `404` for an unknown device). Nothing here needs a profile gate except the capability probe verdicts (Standard and up if they depend on the library).

**MQTT**: `remoment/player/{id}/status` (retained, the `status` object on change only) and `remoment/server/devices` (retained fleet summary). Both published from the same event writer, so they cost nothing extra.
**MCP**: new tool `device_diagnostics` (actions `status`, `events`, `diagnose`, `capabilities`, and, with the admin token, `restart_listener`, `refresh`, `rediscover`), through `ApiBridge`; `list_devices` shows `problem`. Table in `docs/api/mcp.md`.
**Home Assistant** (already in scope via MQTT discovery): a `connectivity` binary sensor and a `last error` diagnostic sensor per device from the new topic; alerts already reach HA.

## 5. Ideas you may have missed (ranked by value for effort)

1. **Reachability ladder** (section 2.2): turns "it does not work" into one sentence. Highest value.
2. **Stale detector + MQTT `unreachable`**: fixes a documented lie in the live updates today.
3. **`expected_offline`**: honest fleet health with intentionally dark devices.
4. **Event log + uptime/flaps**: finds the Wi-Fi spot or the router reboot; nothing records this now.
5. **Latency from every caller** (REST, MCP, scenes), not only the dev page: slow devices become visible during normal use.
6. **IP drift handling** per device with "Find again" and a reservation hint.
7. **Capability reason + unverified marks**: honest about the hardware status, useful for client developers.
8. **Driver lint**: catches the stripped-driver class of bug before a user sees a 500.
9. **"Use this device" panel**: curl, MQTT, MCP and HA names next to the device; the API becomes discoverable from the UI.
10. **Capability matrix and fleet timeline**: cheap once the log and the `capabilities` endpoint exist.
11. **Low battery and flapping alerts** into the existing `Alerts` (`device.flapping`: 4 drops in an hour; `device.battery_low`), with the device page showing active alerts at the top of the health strip.
12. **Support snippet / diagnostics link**: one copy button that produces a redacted block for an issue; `diagnostics:bundle` already exists, this is the per-device slice.

Left out on purpose: per-user device pins or permissions (no accounts), graphs that need a time-series database (the event log and hourly strip are enough), writing to a device through the request console (GET only).

## 6. Every driver feature, usable (decided 2026-11-25)

Today a driver's features reach the user in three hand-wired ways: the REST controllers per contract, the Livewire `DeviceSettings` sections (a fixed `SECTIONS` list) and `source_controls` profiles. A driver method with no controller and no section (anything native to ASE, Sonos, Jointspace, WiiM, Cast that is not in `app/Integrations/Contracts/`) cannot be used at all, and nobody can see what a driver could do. The fix is a **feature catalogue** per device with two layers and one generic way to read and invoke it.

### Layer A: standard features, derived

A map `contract interface → operations` (`App\Domain\Device\Features\ContractMap`): for each of the 40+ contracts, the REST `operationId`s it enables and their request schema from `openapi.yaml`. The catalogue is the device's real driver interfaces (through `DeviceRouting`, so sub devices and Spotify routing count) intersected with the map. Every operation shows **supported / not supported and why** (driver lacks the contract, hardware flag says no, device unreachable). A contract test fails when a contract exists without a map entry, so a new contract can never be forgotten.

### Layer B: native features, one universal engine (decided 2026-11-25)

Do not hand-write a PHP descriptor per driver feature. Layer B is one **feature engine** that produces the same `FeatureDescriptor` from four sources, so a unique driver feature is data, not code. Precedence when two sources name the same key: PHP > manifest > custom > introspected.

`FeatureDescriptor`: `key` (stable, `ase.bluetooth.discoverabilityMode`), `label`, `group`, `kind` (`button`, `toggle`, `number` with min/max/step, `select` with options, `text`, `readonly`, `action` with a params schema), `readable`, `writable`, `risk` (`safe`, `changes_state`, `dangerous`), `verified` (`hardware`, `household`, `docs`, `untested`), `source` (which of the four made it), `help`.

**1. Introspectors: the device describes itself (most value, zero per-feature work).**
- **ASE hypermedia.** The ASE REST API carries `_links` (modify/create/delete) and `_capabilities` (`editable`, `value` enums, `range`) on every resource ([ase-api-map.md](ase-api-map.md); `ApiMapper` already walks it GET-only). Mapping: `editable` + enum becomes `select`, + range `number`, boolean `toggle`, not editable `readonly`, a `create`/`delete` link an `action`. Every ASE device (Essence, Moment, converters, Mozart) gets all its settings as features, including ones the app never heard of.
- **UPnP SCPD.** Each UPnP/DLNA service publishes its action list and argument types, `allowedValueList` and `allowedValueRange` as XML. Mapping: an action becomes `action` with its arguments as the params schema (ranges become sliders, lists selects). Covers Sonos, WiiM, Philips Streamium and any generic renderer through the existing `UpnpSoap` transport. Standard transport actions already in a contract are marked as layer A and not repeated.
- Results are cached per device and firmware (invalidated by the version or a refresh), never re-read per request.

**2. Manifests: declarative features for APIs that do not describe themselves (Jointspace, Cast, WiiM HTTP, ESP firmware).** A data file per driver and optional model/firmware filter (`config/features/{driver}.php`, the same idea as `config/control-profiles.php`): `transport`, `request` (method, path, body with `{param}` placeholders), `read` binding (how to turn the response into the current value, a JSON pointer or a regex), `params` schema, `kind`, `risk`. Adding a feature is adding an entry; no class.

**3. Custom features: the household adds one from the UI.** In the request console an admin runs a GET, sees the response, and chooses "make this a feature": pick the value (click a JSON field), kind, label, group. Stored in `device_features` (scope: this device, or all of this model), exportable and importable as JSON so a good set can be shared and shipped as a manifest later. Writes can only be created for a declared transport and always start `risk: changes_state`, `verified: untested`.

**4. PHP descriptors, the escape hatch** (`ExposesFeaturesInterface`: `features()`, `readFeature()`, `invokeFeature()`) only for logic a template cannot say (a multi-call sequence, a state machine). Expected to stay rare.

**Transports** (`FeatureTransport`: `read(Device, descriptor)`, `invoke(Device, descriptor, params)`): `ase` (hypermedia over the driver's own HTTP client), `upnp_soap`, `http_json`, `jointspace`. A transport always uses the driver's own authenticated client (credentials, pairing, digest) obtained from the driver, so a manifest or a custom feature never holds a secret and cannot reach another host: the target is always the device's own IP.

**Safety defaults** (so auto-generated writes are not a footgun):
- Introspected and custom writes start `changes_state` + `untested`. Reads are free.
- A deny-list of path/action patterns (credentials, passwords, network and Wi-Fi setup, reset, firmware update, pairing keys, `Sessions`) makes a feature `dangerous` (admin token, confirmation) or hidden. The list is data, tested.
- `feature_overrides` (per model or device): hide, relabel, regroup, change risk, pin as a favourite. The first successful call of a feature from the UI offers "worked on my hardware", which sets `verified: household`; it is only a label, never a permission.
- GET-only discovery: introspection and `ase:map` read only, the device-lab rule holds. Nothing invokes a write by itself; tests use fake transports.

### One surface for both layers

| Surface | What |
|---|---|
| REST | `GET /api/devices/{id}/features` (catalogue: layer, group, kind, schema, `supported`, `reason`, `risk`, `verified`, current value when cheap), `GET …/features/{key}` (read now), `POST …/features/{key}` (invoke with `params`; layer A keys dispatch to the existing operation, so one implementation). `risk: dangerous` and anything a contract already guards with the admin token needs the admin token (network settings today). Errors as everywhere: `422 unsupported`, `503` unreachable, `502 driver_error`, `422` validation from the descriptor schema. |
| Web | A **Features** section on `/devices/{id}/technical`: groups, each feature rendered from its descriptor by one generic component (button, toggle, slider, select, form for `action`), the `risk` and `verified` badges, "Copy as curl", the result and latency of the call. Replaces the fixed `SECTIONS` list over time (existing sections stay until the generic one covers them). |
| MCP | tool `device_features` (`list`, `read`, `invoke`) through `ApiBridge`, so an agent can use everything the device can do without a tool per feature. |
| Scenes, HA | Layer A keeps its `operationId`s; layer B steps use `device_feature` with `key` and `params`, validated against the descriptor schema. |
| MQTT | Readable features that a listener already sees publish on `remoment/player/{id}/features/{key}` only when the driver says so (no new polling). |
| Events | Each invoke writes a `command` event (failures and slow calls, plus every `dangerous` call) to the device event log. |

### Rules

- **GET-only request console** (decided): admin, the device's own IP only, shows status, headers, body and latency. It is where a custom feature starts ("make this a feature").
- Writing to a device through anything but a declared feature is not possible. A `dangerous` feature (network settings, factory-style resets) always asks for confirmation in the web UI and the admin token in the API.
- `verified: untested` features are shown and callable (introspected ones included); CLAUDE.md asks to say when behaviour is unverified on real hardware, so the badge is the rule, not a hidden flag. The device-lab rule (GET-only probing of the real B&O devices) stays: nothing here calls a write feature by itself, tests use the fake drivers.
- A driver that implements no features contract still gets layer A, so every device has a complete catalogue.

## 7. Build order

| Step | Content | Size |
|---|---|---|
| 1 | `device_events` table, writer on the five sources, prune task (gated), `expected_offline`, stale detector, `status` derivation (`DeviceStatus` domain class) | M |
| 2 | REST `status`, `health`, `events`, `include=status`; openapi, `devices-technical.md`, tests; MQTT `status` and fleet topic | M |
| 3 | `/devices/{id}/technical`: health strip, timeline, live state, meta, "use this device" (read-only first) | M |
| 4 | Reachability ladder + `DiagnosableInterface` generic rung, `diagnose`, restart/refresh/rediscover (admin), actions on the page | M |
| 5 | `/devices` table view, filters, room grouping, summary strip, bulk actions | M |
| 6 | Capability reasons + endpoint, driver lint, matrix page | S |
| 7 | **Feature catalogue layer A**: `ContractMap` + contract test, `GET …/features`, `POST …/features/{key}` dispatching to the existing operations, generic web component, MCP `device_features` | M |
| 8 | **Layer B engine**: `FeatureDescriptor`, `FeatureTransport` (`ase`, `upnp_soap`, `http_json`), ASE hypermedia introspector, UPnP SCPD introspector, deny-list, `feature_overrides`; GET-only request console | L |
| 8b | Manifests (`config/features/`, Jointspace, Cast, WiiM HTTP), custom features from the console, JSON export/import, `ExposesFeaturesInterface` escape hatch | M |
| 9 | MCP `device_diagnostics`, HA sensors, flapping/battery alerts, export, scenes `device_feature` step | S |

Each step ships alone and is tested (`tests/Feature/Api/DeviceStatusApiTest.php` and a Livewire test per page). Steps 1 and 2 give the API value even before any new UI exists.

## Decisions (2026-11-25)

1. `status` and `events` are **open reads**.
2. Event retention **30 days / 2000 rows per device** (revisit on a real Pi).
3. The **GET-only request console is in** (section 6).
4. **All driver features must be usable** from the web, REST and MCP: the feature catalogue (section 6).

## Still open

- Which introspector first. Proposal: ASE hypermedia (the `ApiMapper` and the `_capabilities` shape exist), then UPnP SCPD (covers the most brands at once). Both need a real device read once to confirm the field shapes; reads are GET-only.

## Built (2026-11-26)

| Step | Where |
|---|---|
| 1 Event log, `expected_offline`, stale detector, status | `Domain\Device\DeviceEvents`, `DeviceStatus`, `DeviceStatusPublisher`, `Listeners\Device\RecordDeviceEvent`, migration `2026_11_26_100000`, tasks `device-stale-check` / `device-events-prune` |
| 2 REST and MQTT | `Api\DeviceStatusController`, [devices-technical.md](../api/devices-technical.md) |
| 3 Technical page | `Livewire\DeviceTechnical`, `/devices/{id}/technical`, `DeviceDiagnostics` |
| 4 Ladder, actions | `DeviceDiagnose`, restart listener, refresh, rediscover |
| 5 Fleet page | `Livewire\DeviceFleet` (cards or table, filters, room grouping, bulk actions), `DeviceList`, `DeviceBulk` |
| 6 Capability reasons, lint, matrix, timeline | `DeviceCapabilityReasons`, `DriverLint`, `/devices/matrix`, `/devices/events` |
| 7 and 8 Features | [device-features.md](device-features.md) |
| 9 MCP, HA, alerts, export, scenes | tools `device_diagnostics` and `device_features`, HA `connectivity` and `problem` entities per device, alerts `device.flapping` and `device.battery_low`, `GET /api/admin/devices/export`, scene operation `invokeDeviceFeature` |

Differences from the design: the ladder is on the technical page and the API only (it is not run automatically for an unreachable device); `stale` marks a device unreachable only once it has been seen up (a state event exists); the fleet table loads statuses only in the table view or when filtering by problems; latency is the last 30 timed calls (`CallTimings`, now recorded for every call through the API, MCP and features, kept in the cache).
