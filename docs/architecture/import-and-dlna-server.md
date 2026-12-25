# Library import (DLNA, other ReMoment server) and ReMoment as a DLNA server: plan

Status (2026-11-28): **part A built** (plan, `AcquireFile` job, `library:import-dlna`, REST, MCP, tests; no web UI yet; see [../api/import.md](../api/import.md)); part C is built through C2 (see [dlna-server.md](dlna-server.md)); B is built on the command line (see [../api/import.md](../api/import.md#import-from-another-remoment-server)); playlists, favorites, wants, history, web UI, REST and MCP for peers are not. Owner decisions of 2026-11-28 are recorded in [v1-roadmap.md](v1-roadmap.md#decisions-of-2026-11-28). Three features that share one idea: the **local library (own files) is the single source of truth**, and files and knowledge can flow into it from elsewhere, or out of it to any DLNA client.

| Part | What | Size | Depends on |
|---|---|---|---|
| A | Import tracks from a DLNA server into the local library | 1-2 days | none |
| B | Import from another ReMoment server: files **plus the metadata and analysis it already computed** | 4-6 days | A's pipeline |
| C | ReMoment as a DLNA MediaServer (browse and play the local library from any DLNA client) | 3-5 days, plus real-device testing | none (independent of A and B) |

Order: **A → B → C**. A builds the shared acquire pipeline B reuses; C is independent and can be moved ahead if the app-less DLNA clients matter more.

Rules that hold for all three (CLAUDE.md, [file-storage.md](file-storage.md), [library-identity.md](library-identity.md)):

- Own files only. Spotify is never imported, never re-served (see C.7 for the one live-stream exception).
- No accounts. A remote server is reached with the **admin bearer token** (`POST /api/admin/login`, one hashed row per install in `admin_tokens`, revocable on the source under Settings › Users). Nothing new is guest-accessible except what the REST API already is.
- Profile gates: everything here needs the library, so **Standard and Full only**. A Control install answers `422 not_available_in_profile` and redirects web pages to `/not-in-profile`; any new scheduled task, worker, route group or nav entry is gated (`config/profile.php`, `Profile::allows('library')`, a test fails for an ungated task).
- Hardware behaviour is unverified until tried: each part ends with a hardware-check list.
- A new REST endpoint gets an MCP tool in `app/Mcp/Tools/` (through `ApiBridge`), a row in `docs/api/mcp.md`, and an entry in `docs/api/openapi.yaml`.

---

## Shared pipeline (built in A, reused by B)

```
source (DLNA res URL | peer /stream) ──HTTP stream──▶ LibraryFiles::upload($filename, $stream)
                                                          │ inbox → hash → tags → FileIndexer → LibraryOrganizer
                                                          ▼
                                    files row + track (LibraryIdentity merges with the existing DLNA/remote track)
```

`LibraryFiles::upload()` already takes a stream, so the importer never needs a temp file or a second code path: the download is piped into it, and the existing indexer, organizer, tag reader, cover extraction and enrichment run unchanged. Two additions:

1. **`App\Domain\Import\AcquireFile` job** (queue `default`, `ShouldBeUnique` per source key): fetch one file, verify, hand it to `upload()`. Idempotent: if the stream's sha256 equals an existing `files.hash` the file is not stored again (the existing duplicate rule), the job just links the track. Retries with backoff; a 4xx from the source marks the item `failed` (kept for the report, not retried).
2. **`import_items` table** (the report and the resume point): `id`, `batch` (ULID), `kind` (`dlna` | `remoment`), `source_id` (DlnaServer id or Peer id), `source_key` (DLNA object id or remote track id), `track_id` (local, nullable until done), `status` (`queued` | `running` | `done` | `skipped` | `failed`), `reason` (`already_local`, `transcode_only`, `no_space`, `http_404`, `hash_mismatch` …), `bytes`, timestamps. Unique on (`kind`, `source_id`, `source_key`). A batch's summary is a query over it.

A pre-flight (`ImportPlanner::plan($items)`) runs before any bytes move and returns counts, total bytes, free bytes on the target location and the list of skips with reasons; the UI and API show it and ask for confirmation (like export's estimate). A bulk import refuses to start when the planned bytes exceed free space minus a margin (`IMPORT_MIN_FREE_MB`, default 1024).

Concurrency: `IMPORT_CONCURRENCY` (default 2) per source via a Redis `throttle`, so a small NAS or another Pi is not hammered. Where it lands: the `inbox` storage location is the landing zone, the `library` location the home (existing roles).

---

## A. Import from a DLNA server

### A.1 What the scanner gives us

`DlnaLibraryScanner` stores a `dlna_url` per server per track (source `dlna:{id}`) from the DIDL `res`. It keeps only one URL. Import needs to choose among several.

### A.2 Choosing the right `res`

A DIDL item can carry several `res` elements (original plus transcodes). `DlnaResourcePicker` picks:

1. Drop resources whose `protocolInfo` fourth field has an `DLNA.ORG_CI=1` flag (the server's own transcode).
2. Prefer the largest `size`, then the highest `bitrate`, then the lossless MIME (`audio/flac`, `audio/x-flac`, `audio/wav`, `audio/L16`) over lossy.
3. If only transcoded `res` remain: **skip with reason `transcode_only`** (never import a transcode silently); a setting `import_allow_transcodes` lets the admin accept them.

The scanner will store the full `res` list (url, mime, size, bitrate, ci flag) in track metadata (`dlna_res`) so the picker needs no new browse, and a re-scan refreshes it. Backfill: a track with only `dlna_url` is re-browsed on demand by its object id.

### A.3 Tags and artwork

A DLNA server serves the original bytes, so embedded tags and cover arrive with the file and the indexer reads them. When the file has no tags (a bare ripped wav), `ImportTagFallback` writes artist, album, title, track number, year and genre from the DIDL into the file through `TagEditor` (safe copy-and-rename write, undo snapshot) **before** indexing, so the track matches the existing DLNA track by name. A DLNA album-art URI is used for the album only when no embedded cover exists (the existing "album without an image" rule).

### A.4 Matching and result

After the file is indexed `LibraryIdentity` merges it with the track the scan created (same key, compatible duration), so the track now has `dlna_url` and a local file: it counts for both libraries and **plays from the file** (existing behaviour, [file-storage.md](file-storage.md)). Decision, default and why:

- **Keep the DLNA source linked** (default). Nothing breaks if the NAS comes back, the track stays in both scopes. `import_unlink_source` (off) would drop that server's `dlna_url` after a verified import ("move" semantics, for people retiring the NAS).

### A.5 Entry points

- `/settings/dlna`: per server "Import to local library" (all, or a folder via the same `root` option the scan has), with the pre-flight dialog.
- Album and artist pages (admin only, since it writes): "Copy to local library" for tracks that have a DLNA source and no file.
- Artisan: `php artisan library:import-dlna {server?} [--root=] [--album=] [--dry-run] [--allow-transcodes] [--limit=]`.
- REST (admin token): `POST /api/admin/import/dlna/plan`, `POST /api/admin/import/dlna`, `GET /api/admin/import/batches`, `GET /api/admin/import/batches/{batch}`, `DELETE /api/admin/import/batches/{batch}` (cancel queued). MCP tool `import_library`. Docs: `docs/api/import.md`.
- Progress shows on the existing queued-task status (`StorageTasks`) and the alerts layer (`import.failed` when more than N items failed).

### A.5b Deleting a server

`/settings/dlna` > Delete (`DELETE /settings/dlna/{server}`, admin login; `App\Domain\Library\DlnaServerRemover`, job `RemoveDlnaServer` on the storage worker) deletes the server and the library that came from it, without contacting the server.

- A track that is also an own file, or on another DLNA server, only loses this source. All others are removed, also those left with just a Spotify id (Spotify is not a library).
- Plays stay as text plays. Favourites on removed tracks and their places in playlists are lost. Albums and artists left empty go.
- Cover addresses on the server are cleared from what stays, so nothing keeps asking for them.
- Refused while an import from the server is queued or running. The page shows "Deleting…" meanwhile; after a failure the button is back and a second run continues.
- *Discover servers* lists a server again when it is still on the network, empty until it is scanned.

### A.6 Risks and open points

- Servers that need the `User-Agent` or `getcontentFeatures.dlna.org: 1` header to serve the original: send both (`getcontentFeatures.dlna.org: 1`, `transferMode.dlna.org: Streaming`).
- Servers that don't support `Range` still work (we don't resume mid-file; a failed file restarts).
- A wrongly tagged source ends up wrongly tagged locally: this is a copy, not a fix. The tag editor and `library:merge-duplicates` apply afterwards as for any file.
- Copyright: the feature copies from the user's own server on the user's own network.

### A.7 Tests and docs

Pest feature tests with a fake DLNA HTTP server (`Http::fake` for the stream, a stub `DlnaContentDirectoryClient`), fixtures in `tests/Support`: picker rules (transcode only, lossless preferred), hash dedupe, resume after a failed item, space refusal, tag fallback, merge with the scanned track, profile gate. Docs: this file, `docs/api/import.md`, `docs/reference/commands.md`, INDEX line, OpenAPI.

Hardware check: a real MiniDLNA and a Synology Media Server (the latter transcodes by default).

---

## B. Import from another ReMoment server

Why this is better than DLNA: the other server already holds, per track, **everything the Essentia/ffmpeg/Chromaprint/ML pipeline computed** (hours of CPU on a Pi or mini PC), plus clean MusicBrainz ids, lyrics, bios and covers. Importing carries that over, so the new server does not re-analyse a library that is already analysed. It is also exact: the source knows the file's sha256 and its own track identity.

### B.1 The peer

`peers` table: `id` (ULID), `name`, `url`, `server_id` (the source's stable id, see B.2), `token` (encrypted with the credentials mechanism, [credentials.md](credentials.md)), `last_seen_at`, `last_cursor`, `rules` (JSON: what to import, below), `status`.

Adding a peer: Settings › Library › Other ReMoment servers: URL + the source's admin password **once**. The importing server calls `POST {url}/api/admin/login` with a client name ("ReMoment import from {name}"), stores only the returned bearer token and forgets the password. The source's admin sees and revokes it under Settings › Users (no new account, [admin-auth.md](../api/admin-auth.md)). A health probe on `GET /api/info` shows version, `api_version`, profile and library size; the peer is refused with a clear message when `api_version` is incompatible or the source's profile has no library.

### B.2 What the source must expose (new, admin token)

Existing `/stream/{track}` already serves the original bytes unauthenticated (so the file transfer needs nothing new). New, under `Route::middleware('admin.token')`:

```
GET /api/admin/library-export/manifest           { server_id, counts, models: {embedding, normalizer_version, analysis_version}, cursor }
GET /api/admin/library-export/tracks?cursor=&limit=200     cursor-paged records, ordered by updated_at then id
GET /api/admin/library-export/tracks/{track}     one record (re-fetch)
GET /api/admin/library-export/covers/{sha1}      an album cover the source holds (processed original)
```

`GET /api/info` gains `server_id` (a UUID generated once, kept in `settings`) so a peer can recognise the same server after an IP change and refuse to import from itself.

One **record** per track, designed to be re-appliable and versioned (`format: 1`):

```
identity:   artist, album_artist, album, title, track_no, disc_no, year, duration, mbid (recording/release/artist),
            isrc, acoustid_id, external ids (never Spotify URIs)
file:       sha256, size, extension, mime, codec, bitrate, sample_rate, bit_depth, channels, stream path
metadata:   enrichment rows (the `metadata` table: genres, tags, lyrics, bios, wikipedia, discogs, lastfm similar)
analysis:   the file_analyses RESULTS columns (loudness, replaygain, fingerprint, bpm, key, danceability, arousal,
            valence, instrumental, mood_tags, genre_tags, waveform, waveform_peak, sections, mood_curve,
            section_sound, quality fields)
embeddings: file_embeddings {model, dim, vector} and, if present, section_embeddings
```

Not exported by default: stem audio (`stem_audio`, large and regenerable) and per-track stem results unless asked (`include=stems`); proxies (made on demand); Spotify-only anything.

### B.3 Applying derived data safely (the core rule)

Derived data belongs to **audio content**, so it is applied only when the downloaded file's sha256 equals the record's `file.sha256`:

1. `AcquireFile` streams the file into `LibraryFiles::upload()` and checks the stored `files.hash` against the record. A mismatch (corrupt transfer, or the importer re-encoded) is `hash_mismatch`: the file is kept, **no analysis is applied**, normal local analysis queues instead.
2. `ApplyRemoteAnalysis` writes `file_analyses` and `file_embeddings` for that file **before the tag editor or organizer can change its bytes**. Import therefore runs `upload()` with the organizer's move only (no retag), and `FileTagSnapshot` is untouched. After a later local retag, the existing `resetFor($hash)` rule applies as always (tags changed ⇒ bytes changed ⇒ results cleared); that is correct and unchanged.
3. **Version compatibility.** Each stage carries the producer's version: analysis stages are applied only when the manifest's `analysis_version` stages match what this server would produce (Essentia vs Essentia+ML: `ANALYSIS_ESSENTIA_ML`; embedding `model` name and `dim` equal to the local model). A stage that does not match is **left empty and queued locally** (e.g. the source ran without ML, the importer has the sidecar: mood and genre are computed here). The importing server never mixes embedding models in one table (similarity would be meaningless).
4. A stage the importing profile can't use (Pi: no embeddings) is simply stored if it matches or skipped; storage cost of embeddings is shown in the pre-flight.

Metadata rows (genres, lyrics, bios, MBIDs) are merged through the same "keep own non-empty value, fill blanks" rule `LibraryMerger` uses, with source `remoment:{server_id}`, so a locally enriched value is not overwritten and an empty lyrics marker (`''` = not found) is only filled from a real remote value.

### B.4 Identity: mapping and idempotence

`import_items` (shared with A) holds (`kind=remoment`, `source_id`=peer, `source_key`=remote track id) → local track. Re-running the import is incremental: ask for records after `peers.last_cursor`; a record already mapped and unchanged (same `file.sha256`, same record hash) is skipped; a changed one (retag on the source) updates metadata, and re-downloads only when the sha256 changed. A track already present locally by hash is mapped without downloading (the same song on both servers costs no bandwidth).

Remote ids are never used as local ids; the stable-id alias table ([library-identity.md](library-identity.md), `IdAliases`) is for local merges only. Matching an incoming record to an existing local track uses `LibraryIdentity` (keys + duration), with sha256 and recording MBID as stronger first checks.

### B.5 What to import (peer `rules`)

Checkbox groups in the dialog, all with a pre-flight size:

| Group | Default | Notes |
|---|---|---|
| Music files and their tags/covers | on | the base; filter by artist/album/genre/added-since, or "all" |
| Metadata and analysis | on | B.3 |
| Embeddings | on when models match | big on Full |
| Playlists | on | names and ordered entries mapped through `import_items`; entries whose track was skipped are dropped and reported |
| Favorites and wants | off | `favorited_at` mapped; wants (wishes) |
| Play history | **off** | `plays` carry a client and time; imported with source `remoment:{id}` and de-duplicated on (track, started_at); off by default because the Last.fm scrobble and stats would change history |
| Smart playlists, scenes, devices, settings | never | not library data; use backup/restore ([backup-restore.md](backup-restore.md)) for a whole-server move |

Whole-server moves (new hardware) are a different job and stay `backup:run` / restore; B is for **merging or seeding a library from another running server**, selectively.

### B.6 Entry points

- Settings › Library › Other ReMoment servers: add, probe, choose what to import, pre-flight, run, history of batches (the same batch table as A, with the report).
- Artisan: `php artisan library:import-peer {peer} [--rules=] [--since=] [--dry-run] [--limit=]`, `peer:add {url}` (password prompt, not an argument), `peer:remove`.
- REST (admin token): `GET|POST /api/admin/peers`, `DELETE /api/admin/peers/{peer}`, `POST /api/admin/peers/{peer}/plan`, `POST /api/admin/peers/{peer}/import`, batches shared with A. MCP tool `import_library` extended (kind `remoment`).
- A scheduled **keep in sync** task (off by default, nightly) is possible later: per peer `schedule` flag, gated by `Profile::allows('library')`. Not in the first cut.

### B.7 Risks and open points

- Source and importer both run the same codebase, so `format` changes need a version in the manifest and a refusal rule (older importer vs newer source: show "upgrade this server").
- Size: embeddings are the biggest part of the record stream; cursor paging and gzip, 200 records per page.
- A source without ANALYSIS enabled sends records with empty analysis; the importer queues local analysis as usual.
- Network: the importer pulls from the source over the LAN; `STREAM_BASE_URL`/`APP_URL` of the source must be reachable from the importer (the record's stream path is relative and joined to the peer URL the importer already uses, so the source's own `APP_URL` does not matter).
- Open question: should B also offer a **live remote library** (browse and play another server's library without copying, as a library provider next to Jellyfin)? It is a different feature (a `MediaServerDriverInterface`/availability provider, [media-servers.md](media-servers.md)); keep out of this plan, revisit after B.

### B.8 Tests and docs

Two apps in one test (a fake source returned by `Http::fake` using the real record builder), covering: hash match applies analysis, mismatch doesn't, model mismatch leaves the stage empty and queues it, incremental cursor, mapping idempotence, playlist ordering with skipped tracks, token revoked mid-run, profile gate. Docs: this file, `docs/api/import.md` (peers + library-export), `docs/api/openapi.yaml`, `docs/api/admin-auth.md` (client name), MCP table, `docs/reference/commands.md`, INDEX.

Hardware check: Pi (Control cannot, Standard receiving) importing from a Full server; two servers on different subnets.

---

## C. ReMoment as a DLNA MediaServer

### C.1 What exists

Client side: `DlnaServerDiscovery`, `DlnaContentDirectoryClient`. Serving: `/stream/{track}.{ext}` already sends the DLNA headers (`contentFeatures.dlna.org`, range seeking) and falls back to a proxy for renderers that can't decode a format. DIDL: `Upnp\DidlLite` builds item metadata for renderers. Data: `LibrarySources` (scopes, hidden files), `LibraryItemArtwork::proxy()`.

### C.2 Pieces to build (`app/Integrations/Upnp/Server/` and `App\Domain\DlnaServer\`)

1. **Announcer (SSDP).** A long-running Artisan command `dlna:serve` (supervisor program, `START_DLNA_SERVER` in `docker/8.4/profile-env.sh`, gated `Profile::allows('library')` and the setting `dlna_server_enabled`): joins 239.255.255.250:1900, answers `M-SEARCH` for `ssdp:all`, `upnp:rootdevice`, the device UUID, `urn:schemas-upnp-org:device:MediaServer:1`, `...:service:ContentDirectory:1`, `...:service:ConnectionManager:1`; sends `NOTIFY alive` at start and every ~half of `max-age` (1800), `byebye` on shutdown, with random response delay up to MX. **Needs host networking** in Docker (multicast does not cross the bridge): the same constraint as the device listeners, so it uses the same compose arrangement.
2. **Device description** `GET /upnp/description.xml`: `friendlyName` (setting, default "ReMoment"), manufacturer, `modelName`, a **stable UDN** (`uuid:` from the `settings` table, generated once, separate from the peer `server_id` of B), `presentationURL` = the web UI, the icon list (the logo as PNG 48/120/256, JPEG for old clients).
3. **ContentDirectory** `GET /upnp/ContentDirectory.xml` (SCPD) and `POST /upnp/ContentDirectory/control` (SOAP): `Browse` (BrowseMetadata, BrowseDirectChildren, filter, StartingIndex, RequestedCount, SortCriteria), `GetSearchCapabilities`, `GetSortCapabilities`, `GetSystemUpdateID` (a counter bumped by the same events that already clear `LibraryCache`), `Search` in step C.5. Eventing (`SUBSCRIBE`/`NOTIFY` of `SystemUpdateID`) is skipped: clients re-browse.
4. **ConnectionManager** `.../ConnectionManager.xml` and control: `GetProtocolInfo` (lists the MIME types we serve, with the DLNA profile names where known), `GetCurrentConnectionIDs` (`0`), `GetCurrentConnectionInfo` (stub). Many clients refuse a server without it.
5. **Object tree** (`ContentTree`): ids are stable strings, not DB ids alone: `0` root; `ar` Artists, `ar:{id}` artist, `al` Albums, `al:{id}` album (children are tracks, ordered by disc/track), `ge` Genres, `ge:{key}`, `pl` Playlists (including smart playlists, evaluated live), `rc` Recently added, `rd` Rediscover shelves (reuse `Rediscover`), `ra` Random albums, `tr:{id}` track item. All built from `LibrarySources::tracks()` so hidden files, `library_leading_source` and scope rules match the web UI. A container child count is cheap and cached (`LibraryCache`). `RequestedCount=0` means "all": cap at 1000 and report `TotalMatches` honestly.
6. **DIDL-Lite for containers and items** (extend `DidlLite` with `containers()` and `items()`): classes `object.container.person.musicArtist`, `object.container.album.musicAlbum`, `object.item.audioItem.musicTrack`; `dc:title`, `dc:creator`, `upnp:artist`, `upnp:album`, `upnp:originalTrackNumber`, `upnp:genre`, `dc:date`; `res` with `protocolInfo` (`http-get:*:{mime}:DLNA.ORG_OP=01;DLNA.ORG_FLAGS=...`), `size`, `duration`, `bitrate`, `sampleFrequency`, `nrAudioChannels`, URL `/stream/{id}.{ext}` built with `StreamUrl::for()` so `STREAM_BASE_URL` rules apply; `upnp:albumArtURI` from the artwork proxy as a **baseline JPEG** (the ESP32 rule also helps old DLNA clients), plus a second `res` for a lossy proxy (`?profile=mp3-mid`) when a client lists no FLAC support (decided per request from the `User-Agent` / `X-AV-Client-Info`; a settings table of client quirks).
7. **Settings page** (admin): Settings › Library › DLNA server: enable, friendly name, which scope (local only by default), which tree entries, client list (the `User-Agent`s seen, last request), the description URL and a "test from this machine" button.
8. **Not in the tree, ever:** Spotify, DLNA items from other servers, anything hidden from the library, files in the inbox location.

### C.3 Scope decisions

- **Local files only**, enforced in `ContentTree`: a track without a present, non-hidden file is not listed. A DLNA-only track is not re-served (it would be a relay; the real server is on the network already).
- **Unauthenticated**, like the REST API and `/stream`; the network guardrails apply ([network-exposure.md](network-exposure.md)). The server only answers on private addresses: requests whose connecting address is public are refused with `403` (the same `ExposureCheck` rules), because UPnP over the internet is a risk with no use here.
- It does not replace MiniDLNA in the Proxmox deployment until C.6 is verified; both can run (different UDNs).

### C.4 Phases

| Step | Content | Done when |
|---|---|---|
| C1 | Description, ConnectionManager, ContentDirectory with the tree and `Browse`, DIDL, setting + page | BubbleUPnP/VLC on a phone browses artists → albums → plays a track (manual URL entry of the description) |
| C2 | SSDP announcer daemon, host networking, supervisor program, profile gate | the server appears in a client's list without typing a URL |
| C3 | `Search` (title, artist, album contains), sort criteria, Rediscover/Recently added/Random shelves, art + client-quirk proxy rule | a client's search box works; a FLAC-less renderer gets the MP3 proxy |
| C4 | Hardware pass and the quirks table (B&O Beosound, Sonos, a TV, a hi-fi streamer, foobar2000), docs, OpenAPI for the settings routes, MCP `dlna_server` status/enable | the checklist below is filled in |
| C5 (optional) | One live entry "Spotify (ReMoment Stream)" pointing at the Icecast `/spotify.mp3` when `LIBRESPOT_ENABLED`; not a library | a DLNA client plays the live stream |

### C.5 Search

`Search` containerID `0`, criteria like `upnp:class derivedfrom "object.item.audioItem" and (dc:title contains "x" or upnp:artist contains "x" or upnp:album contains "x")`: a small parser (`SearchCriteria`) supporting `and`, `or`, `contains`, `=`, `derivedfrom`, parentheses; anything else answers SOAP error 708. Backed by the same indexed queries as the web search.

### C.6 Tests and risks

- Unit: object-id round trip, DIDL escaping (the classic `&`, `<` and non-ASCII bugs), SOAP envelope and fault codes (701 no such object, 709 bad sort, 708 bad search), SSDP packet build/parse with a fake socket, paging and `TotalMatches`.
- Feature: Browse root/artist/album/playlist, hidden tracks absent, Spotify-only track absent, public client address refused, profile gate, description XML valid.
- Risks: client quirks are the real work (Sonos wants `x-rincon` extras, some TVs want DLNA.ORG flags and a profile name, some clients cache the description aggressively); big containers (limit and sort); multicast on Docker Desktop for Mac does not work (develop with the app running on the host, `composer dev`, as the device listeners already require); Windows firewall prompts.
- Hardware check list: B&O Beosound Moment/Core, Sonos (browse via the Sonos app's "Music Library" needs the SMB share on Sonos, UPnP browse works through third-party apps), a Philips TV, WiiM, foobar2000, VLC, BubbleUPnP. Record the result per device in `docs/architecture/hardware-check.md`.

---

## Open decisions (need the owner)

1. **A:** keep the DLNA source linked after import (proposed default), or make "move" the default?
2. **A:** accept transcode-only sources (proposed: skip, opt-in setting)?
3. **B:** play history, favorites and wants default off (proposed), or on?
4. **B:** a pull of derived data from a source on an *older* analysis version: apply anyway when only the model name matches (proposed: yes, record the version) or recompute?
5. **B:** pairing by admin password once (proposed, matches the admin token model) or a node-style approval handshake (the source's admin approves a client request)? The handshake means no password is typed on a second machine, but needs an approval UI on the source.
6. **C:** `dlna:serve` as a separate supervisor program on host network (proposed) versus inside the existing listener fork.
7. **C:** whether the optional live-Spotify entry (C5) is wanted at all.

## Out of scope

Whole-server migration (backup/restore), live remote library browsing, importing Spotify, video, a DLNA push to renderers from the server side (exists), UPnP eventing, DLNA DMR/DMC changes.
