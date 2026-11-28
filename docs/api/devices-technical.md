# Devices: status, health, events, diagnostics

Technical read model of devices (design: [devices-pages.md](../architecture/devices-pages.md)). Reads are **open** like `GET /api/devices`; what acts on a device or can leak internals needs the admin token ([admin-auth.md](admin-auth.md)). Contract: `openapi.yaml` (tags Devices, Admin). MCP: `device_diagnostics`.

## The event log

`device_events` (device, kind, data, time) is written on **transitions only**, never per heartbeat. Kept 30 days and at most 2000 rows per device (`device-events-prune`, daily).

| kind | written when | data |
|---|---|---|
| `state` | the cached state changes (`DeviceStateChanged`) | `from`, `to` |
| `listener` | the listener manager starts, ends, retries a listener; a restart is requested | `state`, `reason`, `failures` |
| `listener_error` | a listener reports an error (same message once per 10 minutes) | `message` |
| `ip_change` | the address changed (by hand or discovery) | `from`, `to` |
| `stale` | a state key expired without a word and the device is marked unreachable (`device-stale-check`, every 5 minutes) | `silent_for`, `last_state` |
| `command` | a driver call through the API, MCP or a feature failed or took over 2 s | `action`, `ms`, `error`, `source` |
| `alert` | an alert of this device is raised or resolved | `kind`, `resolved` |

Uptime, drops and recovery are derived from it, never stored. A device marked `expected_offline` (`PUT /api/admin/devices/{id}`) is left out of the fleet health, its problem is null and it raises no `device.offline`, `listener.down`, `device.flapping` or `device.battery_low` alert.

## Endpoints

| Endpoint | Auth | Returns |
|---|---|---|
| `GET /api/devices/health` | open | `{data: {ok, total, counts: {playing, paused, standby, unreachable, expected_offline, problems}, problems: [{device_id, name, code, message}]}}`; hidden devices are left out |
| `GET /api/devices/{id}/status` | open | `{data: {device_id, state, expected_offline, last_seen, listener: {running, state, since, failures, retry_at, last_error, last_error_at}, last_event_at, uptime: {h24, d7}, flaps_24h, latency_ms: {p50, p95, samples}\|null, battery, problem: {code, message}\|null}}` |
| `GET /api/devices/{id}/events?kinds=&since=&limit=&cursor=` | open | `{data: [{id, device_id, kind, data, at}], next_cursor}` newest first; pass `next_cursor` as `cursor` |
| `GET /api/devices/{id}/capabilities` | open | `{data: [{name, supported, reason, contract, verified}]}`: every capability, why the device has it or not; `verified` is null (nothing claims hardware verification) |
| `GET /api/devices?include=status` | open | the list, each device with `status`; without it the shape is unchanged |
| `GET /api/admin/devices/{id}/diagnostics` | admin | device, status, meta, cached values, address history, call timings, driver lint, capabilities |
| `POST /api/admin/devices/{id}/diagnose` | admin | the reachability ladder |
| `POST /api/admin/devices/{id}/listener/restart` | admin | `202`; the listener manager restarts it within seconds |
| `POST /api/admin/devices/{id}/refresh` | admin | re-reads the sources, clears cached values; `502` when the device does not answer |
| `POST /api/admin/devices/{id}/rediscover` | admin | looks the device up by its identifiers and updates the address: `{found, ip_address, changed}` |
| `GET /api/admin/devices/export` | admin | devices, meta (secret-looking keys `[redacted]`), links, rooms |

`problem.code`: `unreachable`, `listener_retrying`, `listener_down`, `listener_error`, `flapping` (4 drops in 24 h), `battery_low` (15 % and not charging), checked in that order.

### The ladder

`POST /api/admin/devices/{id}/diagnose` runs read-only checks and stops at the first failing one (the rest are `ok: null`): `network` (TCP connect to the driver's ports), `driver` (one read through the driver), `listener` (heartbeat), `events` (last report under 10 minutes), `command` (the last call worked). Each rung has `label`, `ok`, `ms`, `detail`; `verdict` says what to do. The ports per brand are a first guess (B&O ASE 8080, Sonos 1400, Philips 1925/1926, Cast 8009, WiiM 49152/443/80, Jellyfin 8096; a UPnP device uses the port of its stored URL): **unverified on real hardware** apart from ASE.

## MQTT

`remoment/player/{id}/status` (retained, published only when the payload changes): `{state, listener, problem, uptime_h24, flaps_24h, expected_offline}`. `remoment/server/devices` (retained): the fleet counts and `problem_ids`. Home Assistant gets a `connectivity` binary sensor and a `problem` sensor per device from the first.

## Web

`/devices` (fleet: summary strip, cards or table, filters, grouping by room, bulk actions), `/devices/{id}/technical`, `/devices/events`, `/devices/matrix`. See [devices-pages.md](../architecture/devices-pages.md).
