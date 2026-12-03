# Deploy checklist

A living document: what to check on the next deploy, and what is still unverified because a change has only run against test fakes. Not an install guide (see [install-docker.md](../user/install-docker.md), [upgrading-and-backups.md](../user/upgrading-and-backups.md)).

**How to use it.**

- Before a deploy, read **Pending checks** and run the ones for the changes you ship. Tick them in the commit that records the result, with the date and the host (`- [x] 2026-12-10 prod: ...`).
- When a change lands that tests cannot prove (hardware, a real network, the container, a third party), add a block under **Pending checks** in the same commit, headed by the commit and date, with what to try and what a pass looks like.
- When every box in a block is ticked, move the block to **Verified**, one line. A failed check stays in **Pending checks** with what happened.
- **Every deploy** is the standing smoke test; keep it short and add to it only when a failure would be silent.

## Every deploy

- [ ] `docker compose ps`: every service up, none restarting. `docker compose logs --since 10m` has no stack traces.
- [ ] `GET /up` answers 200. `GET /api/info` shows the expected version and `features.profile`.
- [ ] Admin health is `ok` (`GET /api/admin/health` with the admin token, or `/settings/health`): broker, scheduler, queue worker, backup, devices with listeners.
- [ ] Scheduler runs: `php artisan schedule:list` is not empty and a task fired in the last minutes (log or health).
- [ ] Queue worker takes a job: queue length drains after a library scan or any dispatched job.
- [ ] `/devices` loads and shows live state; press play/pause on one real device and the state changes in the UI within a few seconds.
- [ ] An MQTT subscriber on `#` (see [mqtt.md](../reference/mqtt.md)) sees a state event when a device changes.
- [ ] `storage/logs/laravel.log` (and the container logs) have no new errors after clicking through `/devices`, `/library`, `/history`, `/settings`.

## Pending checks

### Laravel 13 upgrade (`e2213d46`, 2026-12-03)

Laravel 12.50 to 13.45, Guzzle 7 to 8, PHP floor 8.3 (the image has 8.4). The suite is green (3265 tests); these are the things it fakes or cannot see.

Boot and config

- [ ] Image builds and the app boots (FrankenPHP/Octane, supervisor programs per profile). Octane workers restart cleanly after `app:upgrade`; see [frankenphp.md](frankenphp.md).
- [ ] `php artisan config:cache`, `route:cache`, `view:cache` succeed (the container does this on start) and nothing in `.env` needs a new key.
- [ ] Sessions and cache: the admin stays signed in across the deploy, or sign in once and it holds. Note if the cache or session keys changed (a cold cache after deploy is fine; stale data is not).
- [ ] `php artisan tinker` starts (tinker 2.11 or 3.x).

The renamed CSRF middleware (stateless routes were returning 500 before the fix)

- [ ] A real renderer (Sonos, B&O, a DLNA TV) plays a local track through `/stream/{id}.{ext}`; seeking works (range requests) and the response has no `Set-Cookie`.
- [ ] An announcement chime plays (`/announce/{name}.mp3`) on a real device.
- [ ] DLNA server: another DLNA client sees the server, browses the shelves and plays a track (`/upnp/description.xml`, ContentDirectory calls in the log).
- [ ] The PWA manifest and service worker load (`/manifest.webmanifest`, `/sw.js`, `/offline`).
- [ ] A normal web form still posts (Settings save, Livewire action): CSRF protection still works on the stateful routes, a POST without a token is rejected (419).

Guzzle 8 (digest auth is now handled in-process and needs the TV to send a challenge)

- [ ] **Philips TV, real hardware** ([philips-tv.md](philips-tv.md), `philips:pair`): pair, read volume, set volume, standby and power on, list and launch an app. If any call fails with "Digest authentication failed because the server did not issue a challenge", the TV answers without a 401 challenge on that path: fix in `JointspaceClient`, not in the test fake.
- [ ] Other outbound HTTP still works: Sonos, Cast, WiiM, Jellyfin, radio streams, podcast feeds, MusicBrainz, Last.fm, Spotify API (one action each).
- [ ] Proxy and TLS settings of outbound calls behave as before (a feed over HTTPS, a self-signed device with `withoutVerifying`).

Packages and integrations

- [ ] Spotify: connect (OAuth), search, play on a device, artist Spotify tab. `aerni/laravel-spotify` is gone; nothing should have used it, so any error here is new.
- [ ] Last.fm connect and a scrobble.
- [ ] MCP: `POST /mcp` lists tools and one device tool and one library tool work; with the admin token the ADMIN tools appear (`laravel/mcp`).
- [ ] Livewire pages: `/receiver`, `/library`, `/stats`, Settings tabs: click through, no console errors, polling (`$wire.$refresh()`) updates.
- [ ] Web Push: subscribe and receive one notification.
- [ ] `device:listen` forks one listener per device and they reconnect after a broker restart; MQTT events and Home Assistant discovery still publish.
- [ ] `backup:run` completes; `backup:restore` into a scratch install if you have not done so since the upgrade.
- [ ] `app:upgrade --check` reports sensibly (the Manager's upgrade and rollback path is the next deploy after this one).
- [ ] `docs/api/openapi.yaml` is served and parses (the Developer page or wherever the spec is shown), since four descriptions were re-quoted.

Not mine to decide, but note it when you see it: any deprecation warning in the logs from Laravel 13 or Guzzle 8.

## Verified

Nothing yet. Move finished blocks here as `- <date> <commit> <what>, host`.
