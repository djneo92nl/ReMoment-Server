```

/$$$$$$$            /$$      /$$                                               /$$    
| $$__  $$          | $$$    /$$$                                              | $$    
| $$  \ $$  /$$$$$$ | $$$$  /$$$$  /$$$$$$  /$$$$$$/$$$$   /$$$$$$  /$$$$$$$  /$$$$$$  
| $$$$$$$/ /$$__  $$| $$ $$/$$ $$ /$$__  $$| $$_  $$_  $$ /$$__  $$| $$__  $$|_  $$_/  
| $$__  $$| $$$$$$$$| $$  $$$| $$| $$  \ $$| $$ \ $$ \ $$| $$$$$$$$| $$  \ $$  | $$    
| $$  \ $$| $$_____/| $$\  $ | $$| $$  | $$| $$ | $$ | $$| $$_____/| $$  | $$  | $$ /$$
| $$  | $$|  $$$$$$$| $$ \/  | $$|  $$$$$$/| $$ | $$ | $$|  $$$$$$$| $$  | $$  |  $$$$/
|__/  |__/ \_______/|__/     |__/ \______/ |__/ |__/ |__/ \_______/|__/  |__/   \___/  
                                                                                                                                                                           
```


# ReMoment

### A modular, network-based media controller layer

ReMoment is a Laravel-based PHP service that acts as a **universal controller** for networked audio and video devices. It is an abstraction layer between user interfaces, automation systems, and a growing ecosystem of network media players, and it doubles as a unified music library across DLNA, Spotify and your own files.

The goal is not to replace native apps, but to provide a **consistent, extensible control surface** for heterogeneous devices that were never designed to work together.

This project is heading for its first public release, 1.0 (see [CHANGELOG.md](CHANGELOG.md)). What is built, what is still unverified on real hardware, and what is missing is written down in [docs/architecture/v1-roadmap.md](docs/architecture/v1-roadmap.md).

---

## What ReMoment Is

ReMoment runs *next to* media servers, streaming services, and playback devices as a **coordination and intelligence layer**. Media stays where it already lives; ReMoment provides the logic that decides how that media moves, appears, and is controlled. It can also serve your own music files itself (see [Own music server](#own-music-server)).

It exposes one REST API (and MQTT topics) for controlling and querying media players across brands and protocols, normalizing:

* Power and availability
* Source selection and per-source controls (CD changer, FM presets, TV digits)
* Transport control (play, pause, stop, next, previous, seek)
* Volume and mute
* Shuffle, repeat and like
* Up next queue
* Now-playing metadata and artwork
* Device settings (bass/treble/loudness, Bluetooth, network, sleep timer, name)
* Playback history and state transitions

Each supported ecosystem is a driver that translates these generic commands into device-specific protocols. Always check a device's `capabilities` before calling a feature endpoint.

---

## Supported Devices

| Ecosystem | Support |
|-----------|---------|
| **Bang & Olufsen ASE** (Beosound / Beolab / BeoPlay V1 and more) | Full: playback, sources, multiroom, power, sound, Bluetooth, network, WiSA and wired speaker setup, sleep timer, library playback |
| **Bang & Olufsen Mozart** platform | Playback, volume, power (standby only), sound, device info, battery, multiroom, DLNA library playback |
| **BeoLink Converter NL/ML** | Added as a device; FM presets of its tuner, join a converter's playing source |
| **WiiM** (LinkPlay: Mini, Pro, Pro Plus, Amp, Ultra) | Playback, volume, queue, sources, power, battery. Built from the vendor documentation, unverified on a real WiiM |
| **Generic UPnP/DLNA renderer**, **Philips Android TV** | Playback and volume where the device offers it; for the TV standby, apps as sources, remote keys and a Jellyfin card |
| **Sonos** | Playback, volume, radio, multiroom, library playback, seek, queue, shuffle, repeat, sources, sound adjustment, battery on portable models |
| **Spotify** | Virtual device (Web API) with seek, queue, shuffle, repeat and like; routes to a mapped speaker via Spotify Connect |

Planned / under investigation: Logitech Squeezebox, Bose SoundTouch, Deezer.

Devices are found with `php artisan device:discover` (SSDP, mDNS, Sonos topology), from Settings › Devices, or added by hand. Which models were checked on real hardware and which are built from documentation only: [docs/user/hardware.md](docs/user/hardware.md). Drivers are composable; Mozart support already ships as separate Composer packages (see `docs/architecture/plugin-architecture.md`).

---

## Features

### Device control
* Live device dashboard, per-device detail page, source manager (hide, reorder, activate)
* **Multiroom** between ASE, Mozart and Sonos, with named presets and a role badge (host / listener) per device; sync groups for devices without multiroom of their own
* **Rooms**: named places devices belong to, a volume maximum per room, volume and pause for a whole room
* **Scenes**: step lists started by hand, on a schedule, by an MQTT message or a device event; alarm with a volume ramp and a server-side sleep timer
* **Announcements** (a short clip on one or more speakers, then back to what they were doing), **sub devices** (a converter or Chromecast connected to a TV) and a device **technical page** with an event log
* **Spotify routing**: while a speaker mapped to a Spotify Connect name plays Spotify, speaker and Spotify behave as one device in web, REST and MQTT
* **Per-device settings** pages and endpoints: sound adjustment, Bluetooth pairing, device name and firmware, network and Wi-Fi, WiSA and wired speaker types, sleep timer
* **Radio**: BeoRadio / TuneIn stations per platform, household-wide favorites, and a relay for streams a speaker cannot play itself
* **Podcasts** (RSS) played on your speakers, with resume position for podcasts, audiobooks and long tracks
* **Battery** level and charging state for portable devices
* Sticky **player bar** for a device pinned in the browser, with play buttons across the library

### Music library
* One record per artist, album and track across all sources (DLNA, Spotify, own files, plays); `library:merge-duplicates` cleans up existing duplicates
* **Libraries** per source with a leading-source setting, scoped browsing (`local`, `streaming`, per library), genres, favorites, recently played, random album, sorting by name, year, added or most played
* **Playback from the library** on any capable device: tracks, albums, artists and playlists, over DLNA first and Spotify second
* **Playlists**: synced Spotify playlists, local playlists, and **smart playlists** built from rules with a live-preview editor and a daily refresh
* Generated **playlist covers** (2×2 mosaics) and **logos** for sources without artwork
* **Discover**: new releases from your artists, rediscover shelves, a daily mix, similar tracks and a catalogue and wishlist of albums you do not own; a **physical collection** (CDs, records, tapes) with CSV import
* **Audio analysis** (Full profile): loudness, BPM, key, mood, waveform, listening modes, library health, and on-demand sections, mood over time and stems per track
* **Export** an album, artist or playlist as a zip for a car radio or MP3 player

### Own music server
* Index your own audio files from local disk or **S3** storage locations, stream them from this server, and play them on your devices
* Inbox import, organizer (`artist/album`), reorganize and verify commands, managed at `/settings/storage` with live status
* **Tag and cover editor** with undo and suggestions from MusicBrainz and the Cover Art Archive

### Metadata and enrichment
* Asynchronous, rate-limited enrichment from **MusicBrainz, Cover Art Archive, Wikipedia, Spotify, Last.fm, TheAudioDB, Discogs** and lyrics providers
* Canonical genres, artist biographies and photos, album credits and mood, scheduled daily via `library:enrich`
* **Last.fm**: scrobbling, now-playing updates, artist enrichment and backfill
* Playback history, listening **stats** (top artists, devices, hourly heatmap)

### Artwork
* Every cover is downloaded once and served as baseline JPEG proxies (512 / 320 / 120) with blurred full-screen backgrounds for the 7" landscape, 3.5" portrait and square 480×480 client screens, plus dominant and text-safe colors
* The web UI and API never hand out original image URLs
* Pre-render and backfill commands, and an **SD card export** zip for touch clients

### Clients and integration
* **REST API** for native apps, documented in `docs/api/` with an OpenAPI contract (`docs/api/openapi.yaml`)
* **MCP server** at `/mcp` so an AI agent can control devices and manage the library (admin tools need the admin token), see `docs/api/mcp.md`
* **MQTT** topics per device (data, progress, state, volume, battery, multiroom, modes), retained where it matters
* **Live updates**: the browser subscribes to MQTT over WebSocket and refreshes Livewire components on push, falling back to polling
* **Client devices** (ESP32, Raspberry Pi, Squeezebox Touch, ...) self-register, are approved by an admin and see only their assigned devices
* `GET /api/info` bootstrap endpoint, and the server announces itself over **mDNS** (`_remoment._tcp`) so clients find it
* `/receiver`, a full-screen now-playing display
* **Home Assistant**: MQTT discovery, events and a generated package, with an opt-in MQTT command path (unverified in a real Home Assistant)
* An installable web app (PWA) with browser notifications and optional background Web Push for alerts

### Administration
* A **single shared admin login** gates setup and configuration; everything else is guest-accessible, matching the REST API. Apps sign in with the same password for a revocable bearer token (`POST /api/admin/login`). There are no user accounts, by design.
* First-time **setup wizard** at `/setup`
* **System health** page: MQTT broker, scheduler and queue heartbeats, failed jobs, per-device listener state
* **Profiles** (`PROFILE=control|standard|full`): Control is device control only and fits a Raspberry Pi with SQLite, Standard adds the library, Full adds audio analysis
* **Backups** every night with an optional second copy on a mounted share or drive, and `php artisan app:upgrade` (backup, migrate, health check, rollback instructions); a **diagnostics bundle** with secrets and addresses left out
* The **Manager**: a service on the host that restarts and upgrades the stack from the web, serves your library as a network share and mounts a NAS (unverified on a real host)
* A **Node** for a Raspberry Pi: line-in, CD ripper and offline sync to a USB stick (unverified on a real Pi, see [docs/user/install-node.md](docs/user/install-node.md))

---

## Related Repositories

This repo is the server only. The companion programs live in their own repositories:

* [ReMoment-Node](https://github.com/djneo92nl/ReMoment-Node): headless Go agent for a Pi or Linux box (line-in, CD ripper, offline sync)
* [ReMoment-Ripper](https://github.com/djneo92nl/ReMoment-Ripper): desktop app (Tauri) that rips a CD and adds it to the library
* [ReMoment-Manager](https://github.com/djneo92nl/ReMoment-Manager): host service that shows, restarts and upgrades the compose project

## Web Interface

Available at `http://localhost`, built with Blade, Livewire 3 and Alpine.js, styled with Tailwind CSS:

* `/devices`: live device grid; playing devices get a full now-playing card with controls, seek and volume
* `/devices/{id}`: now playing, up next, sources, lyrics, "add to library", device settings
* `/library`, `/albums`, `/artists`, genres, favorites, playlists and smart playlist editor
* `/multiroom`, `/rooms`, `/scenes`, `/radio`, `/library/podcasts`, `/history`, `/stats`, `/receiver`, `/setup`, and a Tools menu (export, sync)
* `/settings/*`: DLNA servers, storage, services and keys, Spotify and Last.fm connections, Spotify Connect mapping, client devices, library, analysis, MQTT, profile, the Manager, health

---

## Architecture Overview

ReMoment is not only reactive, but **observant**. Device listeners poll or subscribe to each device and fire events (now playing, progress, state, volume, battery, modes); listeners on those events update a Redis cache, publish to MQTT, store playback history and queue artwork processing.

* **Framework**: Laravel 13 (PHP 8.4), Livewire 3
* **Infrastructure**: Redis (cache, sessions, queue), Mosquitto (MQTT, WebSocket on 9001), Meilisearch
* **Pattern**: `config/devices.php` maps brands and models to driver classes that implement small capability interfaces
* **Clients**: web UIs, embedded devices (ESP32), native apps, automation systems, scripts

Because ReMoment persists enriched playback data, controllers can request **context-aware information** (track details, artwork, history) instead of raw device responses.

Detailed documentation lives in [`docs/`](docs): `api/` for integrators, `architecture/` for server internals, `frontend/` for the UI pages.

---

## Getting Started

### Install

Plain-language and technical guides are in [docs/user/](docs/user/README.md). Pick one:

| Method | Guide | State |
|---|---|---|
| Docker Compose (`docker-compose.prod.yml`, Linux host) | [install-docker.md](docs/user/install-docker.md) | Builds the images from source. Published images are **not available yet** |
| Ansible (Proxmox LXC or any Debian host) | [install-ansible.md](docs/user/install-ansible.md) | Written for the author's Proxmox host; other setups untested |
| Raspberry Pi | [install-raspberry-pi.md](docs/user/install-raspberry-pi.md) | The Pi image is **not available yet**; the Control profile can be installed by hand with Docker |
| A helper Node (optional) | [install-node.md](docs/user/install-node.md) | A `.deb` for a Pi, not tried on a real Pi |

Then follow [first-run.md](docs/user/first-run.md) (setup wizard, the one admin login), [adding-devices.md](docs/user/adding-devices.md), [upgrading-and-backups.md](docs/user/upgrading-and-backups.md) and, before you expose anything beyond your home network, [reverse-proxy.md](docs/user/reverse-proxy.md). The REST API and MQTT have no login by design: keep the server on your LAN.

### Development

```bash
composer setup      # install, env, key, migrate
composer dev        # Laravel, queue, Vite and log viewer
composer test       # run the test suite
php artisan device:discover   # find devices on your network
php artisan library:scan      # import DLNA libraries
```

Developer documentation: [docs/INDEX.md](docs/INDEX.md).

---

## Native & Restored Device Capabilities

Many networked audio products lose functionality over time as companion apps change or disappear. ReMoment reintroduces and preserves **native-like features** by talking directly to device protocols, such as speaker grouping for **Bang & Olufsen ASE televisions**, reconnecting and managing **WiSA speakers** on Beosound Moment-class devices, Bluetooth and network settings, and FM presets of BeoLink converters. The `ase:map` command crawls a B&O device's REST API to discover what else it offers.

---

## Project Status

ReMoment is under active development and is intentionally opinionated:

* Focused on **local network control**
* Designed to be **headless-first** (API before UI)
* Optimized for **long-lived hardware projects** rather than cloud dependency; a Raspberry Pi 2/3 is the minimum hardware (not yet measured on a real Pi)

The API is documented in [docs/api/](docs/api/) with an OpenAPI contract. Much driver behaviour has only been run against fakes, not real hardware: the [hardware table](docs/user/hardware.md) and the changelog say which. New device families are still being added, so expect changes after 1.0 as well.

---

## Naming

**ReMoment** reflects its origins as part of the *Beosound Moment Revival* project, but the scope has expanded into a more general-purpose controller layer.

---

## License & Use

License and contribution guidelines will be defined once the core interfaces stabilize.

## Usage of AI

Some code has been built with the help of AI.
