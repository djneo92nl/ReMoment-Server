# Changelog

All notable changes to ReMoment Server are written here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/). The version number lives in the `VERSION` file.

Wording used below: **built** means the code and its tests exist. **Unverified** means it has only been run against fakes or recorded answers, never against the real hardware or service; the roadmap ([docs/architecture/v1-roadmap.md](docs/architecture/v1-roadmap.md)) and [docs/user/hardware.md](docs/user/hardware.md) say which is which.

## [Unreleased]

### 1.0.0 (not released yet)

This is the first public release. It collects everything built so far; there are no earlier releases to upgrade from. Still to do before the tag: published container images, the Raspberry Pi image, the migration squash and the hardware pass (see "Not in this release" at the end).

#### Devices and brands

- Drivers for Bang & Olufsen **ASE** (BeoSound Essence and Moment, Beoplay M3, M5 and V1), the B&O **Mozart** platform, the **BeoLink Converter** NL/ML, **Sonos**, **WiiM** (LinkPlay), a generic **UPnP/DLNA renderer** driver, the Philips Streamium MCi900, a **Philips Android TV** and **Spotify** as a virtual device. One set of controls over all of them, with a `capabilities` list per device.
- Verified on real hardware: the ASE devices in the author's lab (BeoSound Essence, Beoplay M3, M5 and V1) and the Philips Streamium MCi900. **Unverified:** BeoSound Moment, the converter, every Mozart product (built from B&O's OpenAPI spec), Sonos, WiiM, the Spotify virtual device, and most of the Philips TV (pairing, apps and standby are confirmed; remote keys and waking from deep sleep are not). The generated table is [docs/user/hardware.md](docs/user/hardware.md).
- Discovery (SSDP, mDNS, Sonos topology) with an hourly background scan and an inbox you accept from, or add a device by address.
- **Device features engine** (unverified on hardware): what a device can do is read from the device itself (ASE and UPnP introspection, manifests, custom features, a deny-list and overrides).
- **Sub devices** (unverified): a device connected to another device (a converter, a Chromecast on a TV's HDMI input) follows its host, and commands are routed to whichever one is active.
- **TV control:** Beoplay V1 page, wake by source, number keys, remote keys (API, MCP and a remote card), Philips power, volume, apps as sources and a **Jellyfin** card (continue watching, next up; unverified against a real Jellyfin). Switching HDMI inputs on the Philips TV is not offered (the firmware has no API for it).
- **Media servers:** one abstraction for video servers with Jellyfin as the only driver; other servers are not in this release.
- **Devices pages:** a technical page per device, a reachability ladder, a device event log, table, matrix and timeline views, a fleet status and bulk actions.
- Players that have gone silent for a while (wall panels, apps) are hidden, never deleted.

#### Library and analysis

- **One library across sources:** one record per artist, album and track whether it comes from DLNA, your own files or plays; `library:merge-duplicates` cleans up; old ids keep working after a merge. Spotify is not a library: it is searched and played live and never imported.
- **Own music server:** index your own files from local disk or S3 locations, stream them to your devices, inbox import, organizer, reorganize and verify, managed at `/settings/storage`. **Tag and cover editor** for your files, with undo, and tag and cover suggestions from MusicBrainz and the Cover Art Archive (mp3 and flac tested; m4a, ogg and opus unverified).
- **Metadata and enrichment** from MusicBrainz, Cover Art Archive, Wikipedia, Spotify, Last.fm, TheAudioDB, Discogs and lyrics providers; artist biographies and photos, album credits, lyrics (also on `/receiver`), concerts and related works.
- **Last.fm** scrobbling, now-playing and backfill; the server's own **play history** and **stats** (API, web page, retention setting).
- **Artwork:** every cover is downloaded once and served as baseline JPEG proxies sized for small screens; original image URLs are never handed out.
- **Playlists:** synced Spotify playlists, local playlists, **smart playlists** with a live-preview editor, generated playlist covers.
- **AI assistant** (optional; choosing music tried against Gemini, other providers and playing the result on real speakers unverified): playlists and moods from a sentence (or just play it on a speaker) and your listening in words, with your own key for Gemini, OpenAI or another OpenAI-compatible service, or a local Ollama. Artist and track names are only sent when you switch that on; a daily limit guards the cost.
- **Catalogue and wishlist** (the availability layer): the MusicBrainz discography of your artists shows what you own and what is missing, with wishes that close when you own the album; a **physical collection** (CDs, records, tapes) by barcode or CSV (Discogs export).
- **Discovery:** new releases from your artists (ListenBrainz), rediscover shelves, a daily mix, a Discover hub, similar tracks and a similar-tracks radio, a journey from track A to track B and an artist tour (similar tracks, the journey and the tour are unverified on real audio; the thresholds are starting points).
- **Audio analysis** (Full profile, x86-64 only for the Essentia part): loudness, BPM, key, mood, waveform with real contrast, listening modes (Focus, Party, Sleep, Workout), sound filters, library health reports (suspected transcodes, damaged files, clipping, duplicates, incomplete albums), listening insights. **On-demand per track:** sections, mood over time, stems (Demucs weights are an opt-in download, never fetched by themselves), section similarity, and a stem mixer. The sidecar models are tested against fakes; quality on classical, live and punk material is unverified.
- **Export** of an album, artist or playlist as a zip (MP3, AAC or Opus, loudness option) for a car radio or player, with a signed download and retention.
- **Resume position:** a bookmark for long tracks, audiobooks and podcast episodes, restored on play; "Continue listening" on `/library` (seek timing on real renderers is unverified).

#### Playback and queue

- Playback of library tracks, albums, artists and playlists on any capable device (DLNA first, Spotify second), with a **queue** you can edit (add, play next, remove, move, clear) where the device allows it.
- **Move playback** from one device to another (library queue, radio, Spotify transfer).
- **Spotify routing:** a speaker mapped to a Spotify Connect name behaves with Spotify as one device in the web UI, the REST API and MQTT.
- Per-source controls (CD changer, FM presets, TV digits); per-device settings (sound adjustment, Bluetooth, name, network and Wi-Fi, speaker types, sleep timer, battery).
- **Radio:** stations per platform, household-wide favourites, station-level now playing, and a **radio relay** (ffmpeg to Icecast) for streams a speaker cannot play itself (181.FM, NTS 1 and FIP play on the MCi900; the Pi 3 load and idle stop on a real renderer are unverified).
- **Announcements** (a short clip such as a doorbell or "dinner is ready" played on one or more speakers, which then return to what they were doing), a **line-in** source (see "Node and Pi") and a sticky **player bar** in the browser.
- `/receiver`, a full-screen now-playing display for a tablet or TV, with lyrics.

#### Rooms and scenes

- **Rooms:** named places devices belong to (one room per device), a volume maximum per room, volume and pause for a whole room, a `/rooms` page. Open to everyone, like multiroom presets. Built; unverified on hardware.
- **Multiroom** between ASE, Mozart and Sonos with named presets and a host/listener role badge; **sync groups** for devices without multiroom of their own (a leader plus members with offsets).
- **Scenes:** a list of steps (REST operations or delays) started by hand, on a schedule, by an MQTT message or by a device event; an alarm with a volume ramp, and a server-side sleep timer with a fade. Web editor, REST and MCP.

#### Podcasts and radio

- **Podcasts** (Standard and Full): RSS subscriptions, a scheduled refresh with back-off, episodes played through the same stream-URL path as radio, bookmarks, retention of the newest episodes, `/library/podcasts`. RSS only (no OPML), no proxy for enclosures that use HTTPS or redirect; unverified on real renderers.
- Radio stations and the stream finder are manageable from the web UI and the admin API.

#### Node and Pi

- **Profiles:** `PROFILE=control|standard|full` decides what runs. **Control** (SQLite, no library) is meant for a Raspberry Pi; **Standard** adds the library; **Full** adds audio analysis. A setup-wizard step and `profile:upgrade` (backup first, Control to Standard or Full). Not verified on a Pi: the 24-hour SQLite stress test, a Pi 2 or Pi 3 at all, armv7 images.
- **ReMoment Node:** a small Go agent for a Raspberry Pi or another machine (`.deb` for armhf and arm64, a macOS build), found by mDNS, approved like a client, with roles: **line-in** (capture and stream an input such as a turntable; a CD drive can be played as a source), **ripper** (rip a CD with cyanrip, or an ffmpeg engine on a Mac, with the release chosen from MusicBrainz) and **sync target** (see below). A unified client model lets any client declare roles and capabilities. Built against fakes; the ripper has had a first real rip on a Mac, nothing else has run on a real Pi.
- A desktop ripper app (Tauri, for the Mac) uploads ripped discs.
- Raspberry Pi test plan: [docs/architecture/pi-testing.md](docs/architecture/pi-testing.md). There is **no Pi image** yet.

#### Offline sync

- **Sync to offline targets** (built against fakes, unverified on hardware): rules (playlists, albums, artists, favourites, recently added, most played), an export profile, a size budget and a fill strategy; a stateless plan from what the target holds; signed, resumable downloads. Targets: an app (the iOS offline library pulls), a USB drive or mounted share on a node, or a folder on a Mac or PC through the `remoment-node sync` helper. Offline plays are sent back and enter the history (and Last.fm) with their original time. No scheduled sync in this version, only "Sync now". A recipe for Rockbox players is in [docs/api/sync.md](docs/api/sync.md).

#### Home Assistant and MQTT

- **MQTT** topics per device (data, progress, state, volume, battery, multiroom, modes), retained where it matters; alerts on `remoment/alerts/{kind}`; the browser follows MQTT over WebSocket for live updates and falls back to polling.
- **Home Assistant:** MQTT discovery, events, a generated `rest_command` package (`ha:package`, also a download on `/settings/mqtt`), and an opt-in MQTT command path for scene buttons. Built against recordings; **unverified** in a real Home Assistant and on a real broker. There are no `media_player` entities.

#### Admin, backup and upgrade

- **One shared admin login** and no accounts, by design. Apps sign in with the same password for a revocable bearer token. The gate rule: everything is public **unless it can break how the server connects to a device or service** (device network settings, adding, editing and removing devices, credentials and connections, storage locations, client approval, maintenance).
- **Settings:** services and keys (one page, secrets stored encrypted), storage, DLNA, Spotify and Last.fm connections, client devices, library settings and maintenance, analysis, MQTT, profile, Manager.
- **Health and alerts:** one alert model (queue stuck, scheduler silent, backup stale, storage unreachable, device offline, node offline, rip failed and others); a health page with broker, workers, listeners and external-service probes; **queue management** (per-queue health, pause, resume, cancel, run first); a warn-only alert when the server looks reachable from the internet; browser notifications and optional background **Web Push**; an installable web app (PWA).
- **Backups:** `backup:run` and `backup:restore`, nightly with retention, secrets left out by default, an optional **copy-to path** (a mounted share or drive) with an alert if it fails. Never run against a real MariaDB 11.4 by the project itself.
- **Upgrades:** `app:upgrade` (check, backup, maintenance mode, migrate, caches, restart workers, health check, rollback instructions). The version is recorded and a downgrade is refused. The Ansible deploy backs up first and ends with a check of `GET /api/info`.
- **Diagnostics bundle** (`diagnostics:bundle` and a download on the health page): redacted, never uploaded.
- Install methods: Docker Compose (builds from source), an Ansible playbook for a Proxmox LXC, and FrankenPHP as the web server. The CI runs the tests on SQLite, the front-end build and a MariaDB schema check.

#### Manager

- A small host service next to Docker (not a container) that shows and restarts containers, upgrades the app with a backup first and rolls back, serves the library, exports and inbox as a **network (SMB) share**, and mounts a **NAS share** as a storage location. Own web page and Settings › Manager; installers for Linux (systemd) and macOS. **Unverified** on a real Docker host, Samba host or NAS.

#### API and MCP

- **REST API** documented in [docs/api/](docs/api/) with an OpenAPI contract ([docs/api/openapi.yaml](docs/api/openapi.yaml)) checked by a contract test; `GET /api/info` as a bootstrap with a `features` list so clients do not guess; the server announces itself over mDNS (`_remoment._tcp`).
- **Admin API** for apps: health, clients, devices and discovery, radio, library settings and maintenance, analysis, queues, backups, app tokens, sync, rips.
- **MCP server** at `/mcp` so an AI agent can control devices and manage the library; admin tools appear only with the admin token. Tools go through the REST API, so there is one implementation.
- **Client devices** (ESP32, Raspberry Pi, apps) register themselves, are approved by the admin and see only their assigned devices.
- **Client updates:** the server stores and serves new versions of client apps and firmware (`/api/client-updates/{type}`), published with the admin token: the APK of ReMoment on Moment and ESP32 firmware for over-the-air updates, checked for chip, size and completeness at the upload. The firmware's own side is not built yet, so flashing over the air is **unverified** on hardware.

### Not in this release

- Published container images (a build workflow is written but has never run), the Raspberry Pi image, a Proxmox template and the migration squash.
- Media servers other than Jellyfin, Deezer and Tidal, accounts or profiles of any kind (a permanent rule), importing from a DLNA server or another ReMoment server and ReMoment as a DLNA server (planned for 2.0), the listening microphone on the ESP32.
- A hardware pass for most brands (see the hardware table) and measurements on a real Raspberry Pi.
