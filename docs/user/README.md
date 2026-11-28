# ReMoment user documentation

ReMoment Server is a self-hosted web service that controls networked audio and video devices (Bang & Olufsen, Sonos, WiiM, generic UPnP/DLNA players, Philips Android TVs, Spotify) through one web UI and one REST API. It can also serve your own music files, keep a play history, and publish what plays to MQTT for wall panels and home automation.

It is meant for a **home network**. The REST API and MQTT have no authentication by design; see [reverse-proxy.md](reverse-proxy.md) before exposing it to anything else.

> Status: 1.0 is not released yet. Install methods and features marked "not available yet" do not exist; things marked *unverified* are built but have not run on the real hardware or service. What changed per release: [CHANGELOG.md](../../CHANGELOG.md).

## What you can do with it

- **Control devices** from `/devices` and the per-device page: playback, volume, sources, power, sound settings, multiroom, radio. The same controls exist in the REST API, over MQTT and for an AI agent (MCP).
- **Group devices into rooms** (`/rooms`): a room is a named place; each room can have a volume maximum, and you can set the volume or pause a whole room at once. A device belongs to one room. Rooms are for convenience and open to everyone; they are not accounts.
- **Run scenes** (`/scenes`): a saved list of steps (play a playlist on the kitchen speaker at volume 20, start multiroom, wait, pause) that you start by hand, at a set time, from an MQTT message or when a device does something. A scene can be an alarm with a slowly rising volume. A sleep timer with a fade exists for devices without one.
- **Keep a library** (Standard and Full): your DLNA servers and your own files in one collection, playlists and smart playlists, covers, biographies, play history and stats, Last.fm scrobbling, a wishlist of albums you do not own, and Spotify browsed and played live (never imported).
- **Listen to podcasts** (`/library/podcasts`, Standard and Full): subscribe by RSS address; new episodes appear on a schedule, play on your speakers and remember where you stopped.
- **Resume** long tracks, audiobooks and episodes where you stopped ("Continue listening" on `/library`).
- **Rip a CD** or **record a line-in source** such as a turntable, with a helper [Node](install-node.md) on a Pi.
- **Take music with you**: export an album or playlist as a zip for a car radio, or [sync it to a USB stick or the iOS app](install-node.md#offline-sync-to-a-usb-stick) (Tools menu, admin login, Standard and Full).
- **Home Assistant and MQTT**: devices, now playing and alerts are published to MQTT; the server can generate a Home Assistant package. Unverified in a real Home Assistant.
- **Stay informed**: `/settings/health` shows what is wrong, alerts can reach your browser, and backups run every night.

## Profiles

`PROFILE` in `.env` decides what runs. You pick one at install time; Control can move to Standard or Full later (`php artisan profile:upgrade`), but a higher profile cannot go back to Control.

| Profile | What it does | Database | Suits |
|---|---|---|---|
| **Control** | Controls devices: playback, volume, sources, multiroom, rooms, scenes, radio, play history, alerts, backup, REST API, MQTT, web UI. No music library, no podcasts. | SQLite | Raspberry Pi 2 or 3, wall panels (ESP32) and a few devices. A Pi 2 is unverified: it needs 32-bit images (see [install-raspberry-pi.md](install-raspberry-pi.md)). |
| **Standard** | Control plus a music library: DLNA and own-file indexing, metadata and artwork, Spotify browsing, wishlist, podcasts, export. | MariaDB | Raspberry Pi 3 (1 GB) and up, or an x86/arm64 machine or LXC with 2 GB. |
| **Full** | Standard plus audio analysis (loudness, BPM, key, mood), deep analysis of a track (sections, stems), library health reports, rip upload. | MariaDB | x86-64 (or arm64 without BPM, key and mood), 2 cores and 4 GB RAM or more; 6 GB+ for the mood models. The Essentia part has no arm64 build. |

The RAM and CPU figures are estimates; nothing has been measured on a Pi yet. A page or API call that needs a bigger profile than the one running says so (`/not-in-profile`, or `422 not_available_in_profile`). Details: [system requirements](../architecture/system-requirements.md), [profiles](../architecture/profiles.md).

## Pages

1. Install (pick one)
   - [Docker Compose](install-docker.md): technical. Includes the [Manager](install-docker.md#the-manager-recommended), a host service for restarts, upgrades and network shares.
   - [Ansible on Proxmox](install-ansible.md): technical.
   - [Raspberry Pi](install-raspberry-pi.md): plain language; the Pi image is **not available yet**, a technical person can install the Control profile by hand today.
   - Optional, later: [a helper Node](install-node.md) on a Pi for line-in, CD ripping or offline sync.
2. [First run](first-run.md): the setup wizard and the admin login.
3. [Adding devices](adding-devices.md) and the [hardware table](hardware.md) (generated, with what was checked on real hardware).
4. [Troubleshooting](troubleshooting.md).
5. [Reverse proxy and remote access](reverse-proxy.md).
6. [Upgrading and backups](upgrading-and-backups.md): `app:upgrade`, backups with a second copy, restoring.

Developer documentation (architecture, API contracts) is in [docs/](../architecture/) and [docs/api/](../api/client-devices.md).
