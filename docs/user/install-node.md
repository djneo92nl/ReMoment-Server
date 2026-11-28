# Add a helper to your ReMoment (the Node)

A **Node** is a small program for a Raspberry Pi or another Linux machine that does a job for your ReMoment server: record a line-in source, rip a CD with a drive that is attached to it, or fill a USB stick for offline listening. It is optional: the server works without it. The server itself is installed with one of the methods in [the install list](README.md).

> **Not tried on a real Raspberry Pi yet.** The package is built and checked automatically (against fake drives and fake sound cards); installing it on a real Pi has not been done. The CD ripper has had a first real rip on a Mac, which is the only real-hardware run so far.

## Install

1. Download the package for your Pi from the ReMoment release page: `armhf` for a 32-bit Pi (Pi 2, Pi 3 with 32-bit Raspberry Pi OS), `arm64` for a 64-bit one.
2. In a terminal on the Pi: `sudo apt install ./remoment-node_<version>_armhf.deb`
3. Start it: `sudo systemctl start remoment-node`. (It is switched on for every boot, but the install does not start it, so you can change the settings first.)

The node looks for your server by itself, as long as the server and the Pi are on the same network and the server runs the `avahi-daemon` (the Ansible install does this). If it cannot find it, open `/etc/remoment-node/config.json` and put the address of your server between the quotes after `"server"`, for example `"http://192.168.1.20"`, then run `sudo systemctl restart remoment-node`.

## Approve it

Open ReMoment in your browser, go to Settings › Clients and approve the new node (it shows a pairing code, also visible with `journalctl -u remoment-node`). After approval you can switch on the jobs it may do (line-in, ripper, sync target). A job that needs hardware has one extra step on the Pi, described in the [node README](../../node/README.md#install-on-a-pi-deb).

## What a node can do

Each job is switched on separately after you approve the node, and each needs its own hardware.

- **Line-in:** records a sound card input (a turntable, a CD player, a tuner) and serves it as a stream that your speakers can play. Expect a delay of 2 to 5 seconds: fine for records, not for TV. The title shows as "Line-in"; recognising the music is not built. A CD drive on the node can also be played as a source.
- **CD ripper:** rips a disc to FLAC (`cyanrip` on Linux; an `ffmpeg` engine on a Mac) with tags from the MusicBrainz release you pick, and uploads the files to your library, then marks the CD as ripped in your collection. Use the *Rip this disc* card on `/library/collection` (Standard and Full), or the node panel on the device page. The node never ejects the disc. Not tried on a real Pi.
- **Sync target:** fills a USB stick or a mounted drive with the music you choose (see the next section).

## Offline sync to a USB stick

For a car, a bike or an MP3 player without wifi. Under Tools › Sync (admin login, Standard and Full) you create a *target*, then choose what goes on it: playlists (smart playlists too), albums, artists, favourites, recently added or most played, an audio quality (MP3, AAC or Opus, with an optional loudness setting) and a size budget. *Check drive* looks at the stick; *Use this drive* claims it (nothing is written to a stick until you press that, and only files that ReMoment put there are ever removed). *Sync now* copies new music and removes what is no longer selected; if that would remove more than a third of the files, it waits for your explicit yes. There is no scheduled sync yet, and no eject: remove the stick when the page says the job is done.

The same plan can fill a folder on a Mac or PC with the helper `remoment-node sync`, and the iOS app can keep an offline library from a target; plays made offline are sent back to your history (and Last.fm) with their real time. The Rockbox recipe for an iPod or similar is in [sync.md](../api/sync.md). All of this is *unverified on real hardware*. Technical details: [offline-sync.md](../architecture/offline-sync.md).

## Update and remove

Install a newer package the same way; your settings stay. `sudo apt remove remoment-node` removes the program and keeps the settings, `sudo apt purge remoment-node` removes those too.

Technical details: [node-agent.md](../architecture/node-agent.md).
