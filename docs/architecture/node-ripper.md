# Ripping a CD on a node (workstream 18.1, N2)

Status (2026-11-21): **built against fakes, unverified on hardware.** A ReMoment Node with the `ripper` role reads the disc in its own drive, the server offers the MusicBrainz releases of that disc, the admin confirms one, and the node rips it with cyanrip and uploads tagged FLAC files into the library. Nothing here has run with a real drive, a real cyanrip or a real node. Roadmap: [v1-roadmap.md](v1-roadmap.md) sections 7 and 18. Plan and security rules: [node-agent.md](node-agent.md).

The desktop **ReMoment Ripper** app (`ripper/`) stays: it is for a person at a Mac (and later Windows and Linux) desktop and uploads through the admin upload. The node role is the headless, server-driven variant for a Pi with a drive. Both end in the same ingest (`App\Domain\Storage\FileUploads`).

```
admin card / app / MCP ──▶ POST /api/admin/rips {node_id}              ripper.status ──▶ node reads the TOC, disc id
                              server: MusicBrainz discid (or TOC) lookup ◀── result { present, audio, disc_id, toc, tracks }
                          ──▶ GET  /api/admin/rips/{id}                 state choose_release, candidates[]
                          ──▶ POST /api/admin/rips {node_id, release_mbid}   ripper.rip { release_mbid, disc_id, meta }
                                                                        node: nice ionice cyanrip → temp dir (tags from meta)
                          ◀── progress every 2 s (POST /api/nodes/jobs/{id}/progress { progress })
                                                                        node ──▶ POST /api/nodes/files (Bearer node token), file by file
                              server: PhysicalRipLink, task tray, alert on failure ◀── result { tracks, uploaded, log, warnings }
```

## Flow

1. **Check the disc.** `POST /api/admin/rips { node_id }` queues a `ripper.status` job (an open check is returned again). The node reads the TOC (Linux CD-ROM ioctls), computes the **MusicBrainz disc id** (SHA-1 of the TOC, base64 with `._-`) and answers `{ present, audio, disc_id, toc, tracks }`. No disc: `present: false`. A data or mixed-mode disc: `audio: false`, and a rip of it is refused.
2. **Candidates.** When the check's result arrives (`NodeController::result` → `Rips::afterFinish`), the queued job `LookupRipCandidates` (behind the shared one-a-second `musicbrainz` limiter, retried like the other MusicBrainz jobs) asks MusicBrainz for the releases of the disc id, falls back to a **lookup by TOC** (`lookup: toc`: a different pressing of the same album) and stores `candidates` on the check's result. A candidate is a release whose medium carries the disc id, or else has as many tracks as the disc; it brings artist, title, year, label, catalogue number, country, barcode and the track list (title, artist). A failed lookup is stored as `lookup_error`; the card still lets the admin paste a release id.
3. **Confirm one.** `POST /api/admin/rips { node_id, release_mbid }` needs a check that is at most `RIPPER_DISC_FRESH_SECONDS` (900) old with a disc in it. The release must be one of the candidates, or any MusicBrainz release with a medium of the same track count (looked up on the spot). The server queues `ripper.rip { release_mbid, disc_id, meta { album, artist, year, barcode, label, catalogue_number, tracks[] } }`. One rip per node at a time (`409 busy`); the same release again is the same rip (a double click).
4. **Rip.** The node checks that the disc in the drive still has the same disc id and track count (`disc_changed` otherwise, nothing is created), makes `<temp_dir>/rip-<job id>` (mode 0700) and runs `ionice -c 3 nice -n 15 cyanrip -d <device> -o flac -N [-s offset] [-r retries] -a <album tags> -t <n>=<track tags> …` in it. `-N` switches cyanrip's own MusicBrainz lookup off: **the server is the one place that knows the release**, the node writes what it was told: `MUSICBRAINZ_ALBUMID`, `BARCODE`, album, album artist, date, label, catalogue number and per track title and artist. Progress is parsed from cyanrip's output (a track number and a percentage, lenient) and sent every 2 s, which also renews the job's lease; a cancel from the admin (the answer of the progress call) kills cyanrip, and so does the server no longer knowing the job as ours (`409`).
5. **Check and upload.** All FLAC files must be there (`incomplete_rip: found X of N tracks` otherwise). The node reads each file's Vorbis comments and warns (not fails) when `MUSICBRAINZ_ALBUMID` is missing, since cyanrip's metadata flags are unverified. Each file goes to `POST /api/nodes/files` with the node's own Bearer token. A marker file in the rip's directory remembers which files the server confirmed (a retry of the phase sends only the rest); a failed file is retried five times with growing waits (network errors, 5xx, 408, 429; a 403/422 is final); identical bytes already in the library are kept once on the server, so a repeat is harmless. The temp directory is removed in every outcome, and `cleanStale` removes `rip-<job id>` directories an interrupted run left (only those names, only directly inside the temp directory).
6. **Done.** The node's result is `{ tracks, uploaded: [{name, file_id, track_id}], log, warnings, disc_id, release_mbid }` (the log is cyanrip's log file, capped at 32 KiB, kept on the job). The server then ties the uploaded files to the CD on the shelf: the tags already did it at indexing (`PhysicalRipLink`, see [physical.md](../api/physical.md)), and `Rips::afterFinish` repeats it from the job's release id and barcode, so a ripper that wrote no tags still links. The item is `ripped` and linked to the album. Files that the server knows came from this job are the ones in `files` of the rip.

## Server side

| What | Where |
|------|-------|
| Domain | `App\Domain\Ripper\Rips` (nodes, `start`, `payload`, candidates lookup, alerts, tray tasks), `DiscLookup` (MusicBrainz discid/TOC/release, `normalize`), `RipException` |
| No table | a rip is two kinds of `node_jobs` row: `ripper.status` (the check, its result holds the disc and the candidates) and `ripper.rip`; the id of a rip is its job id. Progress is the job's last report in the cache (`NodeJobs::progressOf`, kept a day), the uploaded file ids are in the cache (`rip:files:{job}`); the outcome is in the job's `result`. **No migration** |
| Job types | `ripper.status`, `ripper.rip` in `NodeJobs::TYPES` (role `ripper`; the check expires after 60 s unanswered, a rip after 1 h; params validated, only typed values) |
| API | `GET /api/nodes/rippers` (open), `POST|GET /api/admin/rips`, `GET /api/admin/rips/{id}`, `POST /api/admin/rips/{id}/cancel` (admin token), `POST /api/nodes/files` (node token); see [rips.md](../api/rips.md); MCP tool `rips` |
| Upload | `App\Domain\Storage\FileUploads` is the one ingest of the admin upload (`POST /api/admin/files`) and the node upload; `Api\NodeFileController` lets a node upload only while it has an accepted or running, not cancelled `ripper.rip` job (`403 no_rip_job`), and never reaches an admin route |
| Web | the **Rip this disc** card (`Livewire\RipDisc`) at the top of `/library/collection`: per ripper node a "Check the disc" button, the candidates with "Rip this", a field for a MusicBrainz release id, a progress bar and Cancel while it runs, the outcome after; starting and cancelling need the admin login. Hidden without a ripper node or outside the profile |
| Task tray | a rip shows as "Ripping artist – album" with a measured percent (the ripping phase is the first 90 %, the upload the rest): `Rips::tasks()` read by `UserTasks::active()` |
| Alert | `rip.failed` (warning, key = the job id): a rip that failed, was lost (the node stopped reporting; lease ran out) or expired (never picked up) in the last `RIPPER_ALERT_HOURS` (24); raised at once when the node reports a failure, by `alerts:check` for lost and expired; resolved when a later rip on that node succeeds or the hours pass; a cancelled rip raises nothing; see [alerts.md](alerts.md) |
| Profile | feature `rip_upload` (Full), like the admin upload of the Ripper app: the routes answer `422 not_available_in_profile`, the card is hidden |
| Config | `config/ripper.php` (`RIPPER_DISC_FRESH_SECONDS`, `RIPPER_ALERT_HOURS`) |

## Node side (`node/`, Go)

| What | Where |
|------|-------|
| Role, config, handlers | `node/ripper.go` (`RipperConfig`, `ripArgs`, `rip`, `upload`, `parseRipLine`), jobs registered in `node/jobs.go`, the role state in the heartbeat (`roles.ripper`: `idle`, `busy`, `error`, `absent` without a drive) and `capabilities.ripper { drive, engine }` |
| TOC and disc id | `node/ripper_toc.go` (`TOC`, `discID`, `tocString`), the drive read in `node/ripper_toc_linux.go` (`CDROMREADTOCHDR`/`CDROMREADTOCENTRY`, `O_NONBLOCK`), a stub that says "Linux only" elsewhere |
| FLAC tags | `node/ripper_flac.go` reads the Vorbis comments (metadata blocks only) |
| Config | `ripper` in the node config: `device` (`/dev/sr0`), `cyanrip`, `temp_dir`, `nice`, `no_ionice`, `offset`, `retries`; `REMOMENT_NODE_RIPPER_DEVICE` |
| Tests | `node/ripper_test.go`: the disc id against vectors from an independent implementation, `ripArgs` (array, escaping, refusal of a free device), param validation, flow through a **fake cyanrip** (the test binary behind a one-line script: ok, fail, incomplete, untagged, slow) with a fake drive and a fake server: upload order and token, retry of one file, a refused upload not retried, cancel kills the ripper, temp directory always clean, disc changed / no disc / data disc refused, one rip at a time, `cleanStale` touching only `rip-<ULID>` |

## Security

- **The drive, the program and the directories are the node's own config**, never a job param. A job carries the release id, the disc id and the tags; the node validates every field again (UUID, disc id pattern, no control characters, lengths, track numbers 1..N in order) and passes them as **arguments** of an argument array (no shell), escaped for cyanrip's `key=value:key=value` strings. Tags become file content and cyanrip's file names, never a path or a command.
- **The node never holds an admin token.** It uploads with its own Bearer token to a node route that works only during its own running rip. A node token reaches no admin route.
- **Write-only.** The node does not eject: no privileged helper (decided 2026-11-20). The UI tells the person to take the disc out. `ripper.eject` is not built.
- `ionice -c 3` and `nice` keep the rip behind the node's other work; one rip at a time per node; the systemd drop-in gives the node what cyanrip needs (`dist/remoment-node.service.d/ripper.conf`: devices visible, `cdrom` group, 384 MB, low CPU and I/O weight).

## Unverified (all hardware)

- **cyanrip itself**: that it builds and runs on a Pi 2/3 (armv7), that the flags in `ripArgs` are right (`-d -o -N -s -r -a -t`; written from its documented options, the first thing to check with `cyanrip -h`), that arbitrary album keys (`MUSICBRAINZ_ALBUMID`, `BARCODE`) reach the FLAC tags (the node warns when they do not, and the server links from the job anyway), the shape of its output lines for the progress parser (lenient on purpose; a rip with unparsed output still ends), that it writes its log next to the files, and how long a disc takes beside analysis.
- **The TOC ioctls** (`CDROMREADTOCHDR`, `CDROMREADTOCENTRY` in LBA format, the lead-out entry `0xAA`, the data-track bit) on a real drive and kernel, and the disc id against a real disc that MusicBrainz knows (only checked against an independent implementation of the specification).
- A **drive that spins down or reports `ENOMEDIUM` late**; a mixed-mode or copy-protected disc; multi-disc releases (the medium is chosen by the disc id; the disc number is not tagged yet).
- The systemd drop-in on Raspberry Pi OS; the 2 s progress ticks and the lease (60 s) on a slow secure rip of a damaged track; an upload of 30 to 40 MB per track on a slow Wi-Fi link.
- The card in a browser with a real rip.

## Not built

- `ripper.eject` (decided: the node is write-only), the retained MQTT topic `remoment/node/{id}/disc` (the disc is read on demand by `ripper.status`; the drive is never polled, so it never spins up by itself), AccurateRip confidence from the log as a field (the raw log is kept on the job; the library health report does not read it yet), flagging an unconfident rip, a resumable upload inside one file (resume is per file), rips from the apps' UI (the API and MCP exist), disc number tags for multi-disc releases, a Windows node (macOS: see below).

## macOS (started 2026-11-24)

The ripper role is being ported so the ReMomentBar app (a node on a Mac, see [unified-client-model.md](unified-client-model.md)) can rip from an external USB CD drive. **Nothing here has run against a drive**: the Mac it was written on has none (`drutil list` is empty).

**Built (unit-tested without a drive):**

- `node/ripper_toc_iokit.go` `parseIOKitTOC`: turns the buffer `DKIOCCDREADTOC` returns (full TOC format, MSF) into the same `TOC` the Linux reader makes, so the disc id and the TOC string for MusicBrainz are shared. Written from Apple's `IOCDTypes.h` (descriptor layout, little-endian bitfields: control is the low nibble, a data track is control bit 2). Tested with synthetic discs: a three-track audio disc (offsets, lead-out, TOC string, disc id length), a data track, a second session, short or odd buffers, an empty drive and a length field that overshoots.
- `node/ripper_toc_darwin.go` `readTOC`: the ioctl itself (`0xC0186464`, a 24-byte struct as on a 64-bit Mac), opening the raw node (`/dev/rdiskN`) read-only. Compiles; **unverified**: the struct layout and request number come from the header, not from a run.
- `node/ripper_prepare_darwin.go` `prepareDrive`: `diskutil unmountDisk /dev/diskN` before the rip, because macOS mounts an audio CD (`cddafs`) and a ripper cannot read it mounted. Only a real `/dev/diskN` or `/dev/rdiskN` node is touched; every other device is a no-op (so tests and Linux are unaffected).
- `ripArgs`: no `ionice` off Linux (`ripperOS`; the Linux tests pin it).

- **`device: "auto"`** (`ripper.go` `resolveDrive`, `findDisc`; `ripper_nodes.go`): a Mac's disc node (`/dev/rdiskN`) exists only while a disc is inserted and N changes with each insert, so a fixed device cannot work. With `"auto"` the node tries the raw whole-disk nodes (`/dev/rdisk[0-9]+`, on Linux `/dev/sr*`), reads the TOC of each, skips whatever is not a CD drive or cannot be opened, and uses the first that answers; `ripper.status` reports `drive` as the node found, the unmount and `cyanrip -d` use that node. Tested with fake nodes and a fake cyanrip (picks the node with a disc, skips the rest, no disc anywhere is `present: false`, the rip passes the found node to `prepareDrive` and `-d`).
- **In ReMomentBar** a "CD ripper" switch declares the role (`capabilities.ripper { drive: "auto", engine: "cyanrip" }`), writes `"ripper": { "device": "auto", "cyanrip": <path> }` into the bundled node's config and looks for `cyanrip` in `/opt/homebrew/bin`, `/usr/local/bin`, `~/bin`, `~/.local/bin`. The admin still switches the gated role on in Settings › Clients.
- **Checked end to end on a Mac with no drive (2026-11-24):** the app declares the role, the admin enables it, `ripper.status` runs through the job path and the node answers `{"drive":"auto","present":false,"candidates":[]}`.

**Not done, and why:**

- **`cyanrip` has no Homebrew formula** (checked 2026-11-24, `brew info cyanrip`), so on a Mac it has to be built from source; whether it reads a Mac drive through libcdio-paranoia, and whether the flags in `ripArgs` and its output lines match, is unknown. The alternative is a different ripper behind the same job (the node only needs files, tags and progress).
- **The drive**: config `ripper.device` is the raw node, e.g. `/dev/rdisk4` (`drutil list` and `diskutil list external` show it). The app has no drive picker yet.
- **Permissions**: reading a raw disk node may need the app to be allowed to access removable volumes; unchecked.

**To verify with a drive:** insert an audio CD, run `go run . -config` with `"roles": ["ripper"]` and `"ripper": { "device": "/dev/rdisk4" }`, then `ripper.status` should answer the disc id and track count (compare the disc id with MusicBrainz), then one rip.

## CD player

Built 2026-11-24, first run against a real drive 2026-11-28 (see "Checked on a real drive" below). The disc in a node's drive as a stream source, next to the line-in
([line-in.md](line-in.md)): the node plays the disc with ffmpeg from a track to the end and pushes MP3 to the server's
Icecast mount `cd-{node id}.mp3`; a speaker with `stream_url` plays that URL (a few seconds of delay). It belongs to the
`ripper` role (one drive): a node that can play says so in `capabilities.ripper.playback`, and playing and ripping exclude
each other on the node (`busy`).

- **Server:** `App\Domain\CdPlayer\CdPlayers` (nodes, mount, describe, `ensureLive`, `stop`, idle `sweep` every minute while something is wanted, `CD_PLAYER_IDLE_SECONDS` 300, `CD_PLAYER_LIVE_WAIT_SECONDS` 25, `CD_PLAYER_SWITCH_WAIT_SECONDS` 3; `config/cd_player.php`), jobs `cd.start { mount, track? }` and `cd.stop` (role `ripper`; the Icecast port and password are added at delivery, never stored), `GET /api/cd-players`, `POST /api/devices/{id}/cd-player { node_id?, track? }` ([openapi.yaml](../api/openapi.yaml)). The disc's tracks and lengths come from the TOC of the last disc check (`ripper.status`, now with `toc` in its disc object): "Check the disc" in the panel.
- **Node** (`node/cdplayer.go`): `cd.start` validates the params (mount `cd-N.mp3`, port, password), refuses while a rip runs (`busy`), finds the disc (`resolveDrive`, so `device: "auto"` works), refuses no disc, a data disc and a track outside the disc, then plays. **macOS** reads the audio CD where macOS mounted it (`/Volumes/<name>/<n> <title>.aiff`, the volume that has the disc's `.TOC.plist`; with none of the disc's data the title is `Audio Track`) through an ffmpeg concat list from the track on (written to `<state_dir>/cd/`, mode 0600) with `-re`; the disc stays mounted (ripping is what unmounts it). **Linux** pipes `cdparanoia -q -w -d <device> <track>- -` into ffmpeg. A play that fails is reported (the heartbeat's ripper role is `error` with the reason), a disc that plays to its end is `idle`; there is no automatic restart. `ripper.rip` answers `busy` while a disc plays.
- **UI:** the node panel on the device page has a CD player section: disc state, the track list with lengths, a device picker with Play per track, "Check the disc" and "Stop CD" (admin).
- **ReMomentBar** declares `capabilities.ripper.playback` and gives the node its ffmpeg path, so the CD player appears when the "CD ripper" switch is on and the admin has switched the role on.

**Unverified:** the push to Icecast with `-re` pacing and a speaker playing it (the dev Icecast is not reachable from the Mac), cdparanoia on Linux, `-re` pacing into Icecast, cdparanoia's stdout WAV on Linux, which track is playing after the first (the stream is one continuous source, so the UI shows only where it started), and the lag when switching tracks. Checked without a disc: the node refuses cleanly (`no_disc`) and the server reports it (`502 cd_not_live`).

## Checked on a real drive (2026-11-28)

An HL-DT-ST DVDRAM GSA-E40N on USB, with an audio CD of 11 tracks (Muse, The Resistance) that macOS mounted at `/Volumes/The Resistance`.

**Works:**

- **Reading the TOC** (`DKIOCCDREADTOC`). The device node (`/dev/rdisk14`) is owned by the logged-in user, so no privileges are needed. The result matches the `.TOC.plist` macOS wrote on the disc: first 1, last 11, lead-out 244525, start blocks 150, 22862, 48864, 66568, 92654 … (the plist's "Start Block" is already the MusicBrainz offset, pregap included). The request number (`0xC0186464`) and the 24-byte struct were checked against Apple's header with a small C program.
- **`device: "auto"`** found the drive, and `ripper.status` through the server's job path answered `present: true`, `audio: true`, 11 tracks, disc id `0fVdp_V8fTg6G7YbFPk9pnroTK0-`, drive `/dev/rdisk14`.
- **The CD player's playlist:** the node found the mounted disc, built the concat playlist from a track, and ffmpeg encoded 40 s of 192 kbit/s MP3 from it, also across the boundary into a track whose title has an apostrophe, a colon and accented letters. Opt-in test: `CD_HARDWARE=1 go test -run RealDisc -v` in `node/` (`cdplayer_hardware_test.go`).

**What the real disc corrected** (all fixed, with tests):

- The ioctl struct had 4 stray bytes of padding in Go, so the buffer pointer landed at offset 24 instead of 16 and the call answered `EINVAL`.
- The track files are `<n> <title>.aiff` (the title from the disc's data, e.g. `8 I Belong To You (+ Mon Cœur S'Ouvre À Ta Voix).aiff`), not `<n> Audio Track.aiff`.
- A disc is recognised by the `.TOC.plist` in its root (a folder of aiff files is not a CD), and an apostrophe in a title or volume name is escaped in the concat list (`'\''`), not refused.

**Not checked yet:**

- **The MusicBrainz match of the disc id.** The server's lookup for this disc failed once with "The MusicBrainz web server is currently busy", so whether MusicBrainz knows this pressing (and so whether the disc id algorithm matches a real release) is open. The algorithm itself matches independent test vectors.
- **A rip**: `cyanrip` is not installed (no Homebrew formula).
- **`prepareDrive`** (`diskutil unmountDisk`): not run, because it unmounts the disc the CD player reads.
- **The CD player's push to Icecast and a speaker playing it**: Icecast in the dev stack has no published port, so a node on the Mac cannot reach it.

## ffmpeg engine (macOS without cyanrip)

Built 2026-11-28. `cyanrip` has no Homebrew formula, so on a Mac without one the node rips with **ffmpeg from the disc as macOS mounted it**: `ripper.engine` is `cyanrip`, `ffmpeg`, or empty (cyanrip, except on a Mac where `cyanrip` is not found, which gets ffmpeg). `capabilities.ripper.engine` says which, and the ReMomentBar app declares the same.

- **How:** `node/ripper_ffmpeg.go`. `findMountedCD` finds the mounted audio CD (the volume with `.TOC.plist`, see the CD player section), every track `<n> <title>.aiff` is converted to `NN - <title>.flac` (16 bit, compression 8) with the tags cyanrip is given: album, album artist, artist (per track when the release has one), title, track number and total, date, label, catalogue number, barcode, `MUSICBRAINZ_ALBUMID`, disc id. File names are made safe (no path separators, colons or control characters, 120 characters). Progress lines (`Ripping track N`, `track N 100%`) feed the same progress bar, a `ffmpeg-rip.log` is left like cyanrip's, and the files take the same way: tag check, upload with the node token, temp directory removed.
- **The disc stays mounted:** this engine reads the mounted files, so `prepareDrive` (the unmount cyanrip needs) is not called.
- **Verified reads:** macOS reads the disc with no error correction, so on a marginal disc a read can differ slightly from the next (see below). The disc is read **in passes**: every track once, then every track again, and only the tracks whose reads do not agree yet are read again, up to 8 reads (`ripper.retries` + 2 when set). A track is verified when two of its reads are identical (the same ffmpeg run writes the FLAC and prints the MD5 of the decoded audio). The reads of a track are never back to back, because **a drive serves recently read data from its own cache and can repeat a wrong read unchanged** (seen on a real disc: two identical rips of track 10 were both wrong, five later reads agreed on another version): the second read of a track comes after the other tracks, and when only one track is left a flush read of 30 s of another track comes first. A track for which no two reads agree is kept (the last read), named in the result's warnings, and the job still completes. The log shows the reads per track.
- **What it is not:** there is still no error correction and no AccurateRip check, and the result always carries a warning saying so; use cyanrip where it exists for a verified rip.
- **Tests:** `node/ripper_ffmpeg_test.go` (engine choice, file names, command and tags, a full rip through the real flow with a stub ffmpeg and a fake mounted disc: upload order, no unmount, the warning, clean temp directory, a disc that is not mounted or lacks a track).

### First real rip (2026-11-28)

Muse, The Resistance, 11 tracks, ripped with the ffmpeg engine from the mounted disc through the whole flow: the admin chose the release by id (MusicBrainz had no match for this disc by disc id or by TOC, so the card's "paste a release id" path was the one that worked; the release was one of the standard 2009 11-track editions, Warner Bros. Records, barcode 825646874347), the node converted the 11 tracks to FLAC (about 36 MB for the first), uploaded them with its token, and the server linked them to the library's existing album of the same name: every one of its 11 tracks has a file, the first streams as `audio/flac` with the size of the uploaded file. The job carried the warning that the rip is not error-checked or AccurateRip-verified.

Open: whether the chosen edition is the one in the sleeve (the tags are the same across these editions), an AccurateRip check (needs cyanrip), and the Icecast push of the CD player.

### The first rip was not trustworthy on track 1 (2026-11-28)

After the first rip the audio was compared with the disc: decoding each library FLAC and each track read straight from the mounted disc, **10 of 11 tracks were bit-identical**. Track 1 was not: reading it from the disc twice gave two different results (they differ at 38 s, 16 bytes), and the ripped file differed from a fresh read at 0.4 s (358 bytes). So this drive and disc make small random read errors that macOS neither corrects nor reports, and the first version of the ffmpeg engine copied whatever one read gave. That led to the verified reads above (two identical reads per track). The bitrates (741 to 1073 kbit/s for lossless 16-bit/44.1 kHz stereo FLAC, i.e. 50 to 76 percent of the CD's 1411 kbit/s) are normal for loud, dense rock and were not the problem. The library's track 1 still holds the unverified read until the disc is ripped again.

### What the repeated reads showed (2026-11-28)

The disc reads unreliably on this drive in bursts: a second rip with back-to-back verified reads still produced two wrong files. Judged by five to seven further reads of each disputed track (a per-sample majority, which found no disputed sample at all, the later reads all agreeing):

- **Track 1:** the first rip had 347 wrong bytes (about 87 stereo samples); the second rip's copy was right.
- **Track 4:** the first rip's copy was right (7 identical reads); the second rip's copy, the last of 8 reads that never matched, had 34 wrong bytes.
- **Track 10:** the first rip's copy was right (5 identical reads); the second rip's copy had 2 wrong bytes although it came from two identical reads, which is what led to the pass-based reading above (the drive cache).

The library keeps one copy per track: the versions the repeated reads agree on. The other three were deleted. The seven other tracks were identical across both rips.
