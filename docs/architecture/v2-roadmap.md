# v2.0 scope and roadmap

Status: **list started 2026-11-23, nothing built.** The v1.0 list is [v1-roadmap.md](v1-roadmap.md) and stays the map for 1.0 and 1.x; this is the separate list for 2.0. An item is added here when it is wanted but does not belong in 1.0 or 1.x. Detail lives in the per-system doc each row links to; this is only the map.

Effort: S = days, M = 1–2 weeks, L = several weeks. Priority is **proposed** until the owner confirms it (no Must/Should split yet: 2.0 has no release criteria written).

## Theme

**The local library becomes the single source of truth, and knowledge and files move freely in and out of it:** in from a DLNA server or another ReMoment server (with everything that server already computed), out to any DLNA client without the app. And the library gets owners: every person has a personal library on the same server, other libraries (local or on another ReMoment server) are browsable.

## Overview

| # | Workstream | Effort | Depends on | State | Plan |
|---|---|---|---|---|---|
| 1 | Import from a DLNA server into the local library (picks the original `res`, tag fallback from DIDL, shared acquire pipeline `AcquireFile` + `import_items`, pre-flight with sizes and free space, per server/folder/album, REST + MCP + Artisan) | S–M (1–2 days) | file storage (`LibraryFiles::upload`), DLNA scanner | plan | proposed first |
| 2 | Import from another ReMoment server: files plus the metadata, MBIDs, lyrics, `file_analyses` results and embeddings it already computed; peers paired once with the admin token, `library-export` API on the source, apply gated on the file's sha256 and matching model versions, incremental by cursor, playlists (favorites, wants and play history optional) | M–L (4–6 days) | 1 (pipeline), `server_id` in `GET /api/info` | plan | proposed second |
| 3 | ReMoment as a DLNA MediaServer: SSDP announcer (`dlna:serve`, host networking), device description, ContentDirectory (`Browse`, later `Search`), ConnectionManager, object tree (Artists, Albums, Genres, Playlists, Recently added, Rediscover, Random) of the local files only, optional live Spotify-stream entry | M (3–5 days plus real-device testing) | none (independent of 1 and 2) | plan | proposed third, can move ahead of 2 |
| 4 | Multi-user libraries: profiles as library owners (separate from the admin gate), one file stored once with many owners (sha256) so a duplicate upload only adds an ownership link, per-user playlists/wants/favorites/history/stats/Spotify and Last.fm connections/queue attribution, browsing other local libraries, an "expose to other servers" switch per library, remote libraries as a browse/stream/copy source | L (several weeks) | 2 (peer connection, sha256 dedup, `server_id`); migration of the existing library | plan written 2026-11-23 ([multi-user.md](multi-user.md)), nothing built | proposed fourth; the 2.0 headline |

Workstreams 1–3: full design, phases, risks, tests and the seven open decisions: [import-and-dlna-server.md](import-and-dlna-server.md).

## Order and dependencies

1 → 2 share the acquire pipeline (stream into `LibraryFiles::upload`, `import_items` as the report and resume point, the pre-flight), so 1 is built first even when 2 is what is wanted. 3 needs neither and can run in parallel or first if apps-less DLNA clients (B&O, Sonos, TVs, hi-fi streamers) matter more than importing.

Workstream 4 builds on 2: the peer connection, the sha256 identity and the incremental fetch are reused for "browse another server's library" and "copy a track into my library". Its first phases (profiles, ownership, per-user data) do not need 2 and can start earlier.

## Workstream 4: multi-user libraries (decisions of 2026-11-23)

Agreed so far, in conversation with the owner; the full plan is [multi-user.md](multi-user.md).

- **Identity is not admin.** The admin gate stays the single shared login for settings that can break things. A **profile** is a named library owner: no registration, no roles, no password. A device or browser picks "who am I" (cookie for the web UI, header or profile token for API/ESP32 clients), with an **optional PIN** per profile. A guest (no profile) still sees everything local, read-only. A profile never grants admin rights.
- **One file, many owners.** Files are stored once, keyed by sha256. Upload hashes first: a known file only gets an ownership link, no second copy. "Remove from my library" drops the link; the file goes with the last link. Ownership attaches at the track level (`LibraryIdentity`), so different encodings of one recording still count as one track.
- **Personal data per profile:** playlists, wants and favorites; history, stats and insights (Rediscover, daily mix, journeys); Spotify and Last.fm connections; queue and playback attribution (playback itself stays one per device).
- **Visibility:** local libraries are open to everyone on the server. Exposing a library to other servers is an opt-in switch per library, off by default.
- **Remote servers:** added by URL on a trusted network (no pairing handshake); browse and stream read-only, plus **copy to my library** (queued download, sha256 dedup). The exposure switch is the only guard, so show a warning when it is turned on and document a VPN/Tailscale route for internet use. This replaces the admin-token pairing of workstream 2 for browsing; whether workstream 2 keeps the token pairing for file/metadata import is open (see below).
- **Migration:** the upgrade asks for a first profile name; that profile inherits the whole existing library, history, playlists and connections. Reversible, with schema baselines.
- **Profiles:** Standard and Full only (the Control profile has no library); everything gated with `Profile::allows('library')`.
- **Phases (proposed):** 1 profiles, selection, middleware, docs; 2 ownership + sha256 dedup + upload + migration; 3 per-user playlists/history/stats/connections; 4 browse other local libraries, expose switch; 5 remote source, then copy; 6 profile-pick and PIN UI, OpenAPI, MCP, tests.

## Rules that carry over from 1.0

- Own files only: Spotify is never imported or re-served; DLNA is never "local" until its files are imported.
- No accounts: peers use the admin bearer token, nothing new is guest-accessible beyond what the REST API already is. **Proposed change for workstream 4** (not yet applied to CLAUDE.md): profiles are library owners, not accounts (no registration, no roles, no password beyond an optional PIN), and the admin gate stays separate. CLAUDE.md's "Auth Model" and the no-accounts memory are rewritten when workstream 4 is confirmed.
- Standard and Full profiles only; every new scheduled task, worker, route group and nav entry is gated (`Profile::allows('library')`).
- Every endpoint gets an OpenAPI entry and an MCP tool; hardware behaviour is marked unverified until tried.

## Candidates (not committed)

Carried from the 1.0 list or the plan above so they are not lost; none is scheduled.

- **Live remote library:** now part of workstream 4 (remote libraries as a browse/stream/copy source), as a library provider next to Jellyfin ([media-servers.md](media-servers.md)).
- **Keep in sync:** a nightly scheduled peer import per peer (off by default).
- **Second media-server driver** (Emby or Plex), decided "after 1.0" in [v1-roadmap.md](v1-roadmap.md) workstream 15.
- **Hosted relay and key service,** "after 1.0" in the same document.

## Open decisions

The seven in [import-and-dlna-server.md](import-and-dlna-server.md#open-decisions-need-the-owner) (source linking after DLNA import, transcode-only sources, import defaults for history/favorites, analysis version rule, pairing method, where `dlna:serve` runs, live-Spotify entry). Record the answers here when decided, with a date, like the 2026-11-20 block in the v1 list.

Open for workstream 4 (the full list is in [multi-user.md](multi-user.md#open-decisions)):

- Does one track owned by several profiles show once (with an owner list) or per owner in "everything" views? Leaning once.
- Deleting a profile: hand its library to a shared "House" owner, or delete it?
- Does workstream 2 keep token pairing for file and metadata import, or share the open-by-URL connection?
- Guests: does their playback leave history anywhere? Leaning no.
- Per-user Spotify: each profile connects its own; how does a device that plays Spotify pick whose account? Follows the profile that started playback.
