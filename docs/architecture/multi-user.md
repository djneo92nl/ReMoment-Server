# Multi-user libraries (v2.0 workstream 4): plan

Status (2026-11-29): **phases 1 and 2 built, partly** (the identity: owners, chooser, cookie/header/token, middleware, admin page; ownership links, add/remove from my library, upload claims, `owners:adopt`, House hand-over; see [../api/owners.md](../api/owners.md)). Phase 2 is complete (scans and imports claim ownership too); the `profile_id` columns of phase 3 are not built. Phases 3-6 are a plan. In code the word is *owner* (`LibraryOwner`), in the UI *profile* (decided 2026-11-28); the House owner and the other 2026-11-28 decisions are in [v2-roadmap.md](v2-roadmap.md#decisions-of-2026-11-28). Decisions were taken with the owner in conversation on 2026-11-23 and are recorded here and in [v2-roadmap.md](v2-roadmap.md) (workstream 4). Where something is only a lean, it is listed under *Open decisions*.

Every person gets a **personal library** on the same server. Other libraries, on this server or on another ReMoment server, can be browsed, streamed and copied from. A duplicate upload never stores a second file.

## Principles

1. **Identity is not admin.** The admin gate stays what it is: one shared login for settings that can break things ([admin-auth.md](../api/admin-auth.md)). A *profile* only says whose library, playlists and history these are. A profile never grants admin rights, and admin rights never come from a profile.
2. **A profile is not an account.** No registration route, no roles, no per-user password. The admin creates profiles under Settings; a browser or device picks "who am I"; a profile may have an optional PIN. This replaces the old "no profiles, ever" line in CLAUDE.md, which is rewritten when this is confirmed (see *Docs to change*).
3. **A guest is still a first-class visitor.** No profile means: read everything local, play, no writes to any library, nothing attached to anyone.
4. **One file, many owners.** Bytes are stored once (sha256). Ownership is a link.
5. **Open locally, opt-in outward.** All local libraries are visible to everyone on this server. A library is visible to other servers only when its owner turns that on.
6. Standard and Full profiles only; the Control profile has no library. Every new scheduled task, worker, route group and nav entry is gated with `Profile::allows('library')`.

## Data model

New tables (names are proposals):

| Table | Columns | Notes |
|---|---|---|
| `profiles` | `id`, `name` (unique, case-insensitive), `slug`, `color`, `pin_hash` (nullable), `exposed` (bool, default false), `created_at` | Not the existing `User` model (the admin). The admin creates, renames and deletes profiles. |
| `profile_tokens` | `id`, `profile_id`, `token_hash`, `name`, `last_used_at` | Only for PIN-protected profiles on API/ESP32 clients, same pattern as `admin_tokens`. Revocable. |
| `library_ownerships` | `profile_id`, `track_id`, `created_at` | Unique on the pair. "Track `T` is in `P`'s library." The file(s) are reached through `track_files`. |

Changed tables (a nullable `profile_id`, filled by the migration):

- playlists and playlist items, wants (wishlist), favorites
- `plays` (history); the stats, Rediscover, daily mix and journey queries filter by it
- `playback_positions`, podcast subscriptions and episode state
- per-profile service sessions: the Spotify and Last.fm *user* sessions (OAuth), not the app credentials (`client_id`/`secret` stay global, see [credentials.md](credentials.md))
- the queue entry (`added_by`), so playback is attributed while playback itself stays one per device

Not changed: `artists`, `albums`, `tracks`, `files`, `track_files`. The catalogue stays one record per thing ([library-identity.md](library-identity.md)); ownership is a layer on top.

## Library and dedup

```
upload (profile P) ──▶ LibraryFiles::upload() ──▶ sha256
                         │ hash already in files?
                         ├─ yes: no new bytes; track = the existing one ─▶ ownership(P, track)
                         └─ no : inbox → tags → FileIndexer → organizer ─▶ ownership(P, track)
```

- `LibraryFiles::upload()` already refuses to store a known hash twice ([file-storage.md](file-storage.md)); the change is that it **then adds the ownership link** instead of stopping. The upload response says `duplicate: true` and whose library it was added to.
- Ownership is at the **track** level. The same recording in a different encoding is a different file but the same track through `LibraryIdentity`, so "I own this track" holds for both.
- **Remove from my library** deletes the ownership link only. A file is deleted when the track has no owners left *and* nothing else uses it, through the existing `deleteTrack` rule ("a track whose last file is deleted is removed, unless another source still plays it"). Admin removal and storage tools keep acting on the file itself.
- The organizer path layout (`{album artist}/{album} ({year})/…`) stays shared; it does not contain the owner, so two owners never cause two paths.
- Scan and import jobs (`library:scan-files`, DLNA import, workstream 2) run **as a profile** (an argument, default: the first/only profile). Files found by a scan that no profile owns are owned by the profile chosen for that location (a `storage_locations.profile_id`, nullable = "House", see *Open decisions*).
- `library:merge-duplicates` merges ownership links when it merges tracks (union, never loss).

## Selecting a profile

| Client | How |
|---|---|
| Web UI | A profile chooser (header menu and a first-visit page). The choice is a signed cookie. A PIN-protected profile asks for the PIN once per browser. |
| API / ESP32 / apps | `X-Profile: {slug}` for an unprotected profile; a PIN-protected one exchanges its PIN at `POST /api/profiles/{slug}/login` for a profile token (`Authorization: Bearer`), like `POST /api/admin/login`. |
| MCP | An optional `profile` argument on the tools that read or write personal data; resolved in `ApiBridge`. |
| No choice | A guest: `profile = null`. |

Middleware: `profile` (resolves the profile or null, never rejects) and `profile.required` (writes to a library, personal playlists, favorites; answers `401 profile_required`). The existing `admin.token` group is untouched, and admin routes ignore the profile.

PIN: 4–8 digits, stored hashed, rate-limited. It keeps a child from acting as a parent, not a determined attacker; say so in the UI.

## Per-profile services

- **Spotify and Last.fm:** each profile connects its own account (the OAuth callback stores the session against the profile). Playback of Spotify on a device uses **the profile that started it**; a guest cannot start Spotify. Scrobbling goes to that profile's Last.fm. Spotify Development Mode allows 5 users per Client ID ([credentials.md](credentials.md)); say so on the connect screen.
- **History, stats, insights:** computed per profile. An "everyone" view (the household's top tracks) is a separate aggregate the stats page may offer.
- **Playlists:** personal by default, with a `shared` flag so a household playlist is visible and editable by all profiles. `PlaylistEditor` ([api/mcp.md](../api/mcp.md)) takes the acting profile.
- **Wants and favorites:** personal. The "want" on a streaming track stays as it is, per profile.

## Browsing other libraries

- **Local:** `GET /api/libraries` lists the profile libraries (`id`, `name`, `track_count`); `?library={profile}` on the library browse and search endpoints filters to one owner. The default view is **all libraries**; a track owned by several profiles appears once with its owners listed (open decision). The UI gets a library switcher (Mine | Everyone | {name}).
- **Remote:** another ReMoment server added by URL is one more library provider next to Jellyfin ([media-servers.md](media-servers.md)). It is **read-only, browse and stream**; no bytes are stored. Which libraries it shows is what that server exposes (below).

## Exposing to other servers

- A per-profile switch `exposed` (default off). When on, `GET /api/library-export` and `/stream/{track}` on this server answer a request from another server for the tracks of exposed profiles only. This extends the `library-export` API planned in workstream 2 ([import-and-dlna-server.md](import-and-dlna-server.md)); same contract, filtered to exposed owners.
- Peers are added **by URL on a trusted network, with no pairing handshake** (the owner's choice). The `exposed` switch is therefore the only guard. Turning it on shows a warning ("anyone who can reach this server can read and stream this library"); the docs describe Tailscale or a VPN for use over the internet. Nothing is exposed by default, and private data (history, playlists, wants, tokens) is **never** part of what is exposed.
- Whether workstream 2's admin-token pairing is kept for the heavier "import files and analysis" path or replaced by this open connection is an open decision.

## Copy to my library

From a remote library (or another local profile's library, which is just a link): **Add to my library**.

- Local source: add `ownership(me, track)`; no bytes move.
- Remote source: `AcquireFile` (the shared pipeline from workstream 1) streams the file into `LibraryFiles::upload()`; the sha256 dedup applies, so a file already here only gets the link. Progress and failures are `import_items` rows, the same report and resume point as the imports.
- The remote's metadata, MBIDs, lyrics and analysis are applied under workstream 2's hash-and-model-version rule when the file matches.

## Migration

`php artisan app:upgrade` (and the first web visit after upgrade) asks for the **first profile name**. A reversible migration then:

1. creates the profile,
2. creates `library_ownerships` for every existing track that has a file,
3. sets `profile_id` on the existing playlists, wants, favorites, plays, positions and service sessions,
4. sets `storage_locations.profile_id` for the existing locations.

Guests and the admin login are unchanged. Tests cover the migration up and down, plus the schema baselines that the repository keeps for new tables.

## API, MCP and docs

- New: `/api/profiles` (list, create, update, delete: admin), `/api/profiles/{slug}/login`, `/api/libraries`, ownership add/remove on tracks and albums, the `exposed` switch (admin or the profile). Each gets an OpenAPI entry and an MCP tool in `app/Mcp/Tools/` through `ApiBridge`, with a row in `docs/api/mcp.md`.
- Changed: every personal endpoint (playlists, wants, favorites, history, stats, positions, Spotify and Last.fm connect) takes the acting profile and answers `401 profile_required` or `403` for another profile's private data.
- Docs to change when built: CLAUDE.md (*Auth Model*, *Core conventions*), the no-user-accounts memory, [admin-auth.md](../api/admin-auth.md), [library-identity.md](library-identity.md), [file-storage.md](file-storage.md), [profiles.md](profiles.md) (name clash: that file is about *install profiles* control/standard/full; call these "library profiles" in prose or rename in code, see *Open decisions*), the frontend docs for the chooser and library switcher, `docs/reference/rest-api.md`.

## Phases

| # | Phase | Result | Size |
|---|---|---|---|
| 1 | Profiles table, chooser, cookie/header/token, middleware, admin UI, docs rewrite | A selected profile exists everywhere; nothing is filtered yet | M |
| 2 | Ownership table, upload with dedup, remove-from-library, migration of the existing library, scan-as-profile | Personal libraries; duplicate uploads add a link | M |
| 3 | Per-profile playlists, wants, favorites, history, stats, positions, Spotify and Last.fm sessions, queue attribution | Everything personal is personal | L |
| 4 | Browse other local libraries (API, MCP, UI switcher), `exposed` switch, `library-export` filtered | Household browsing; the outward door, closed by default | M |
| 5 | Remote provider (browse and stream), then copy-to-my-library via the shared acquire pipeline | Other servers' libraries | M–L (needs workstream 2) |
| 6 | PIN flow, polish, OpenAPI, MCP, tests, hardware check on ESP32 and the Pi | Releasable | S–M |

Phases 1–4 do not depend on workstream 2; 5 does.

## Risks

- **Scope of "per profile".** History, stats, Spotify sessions and the queue touch many queries. Phase 3 is the long one; a missed query leaks one person's data into another's view. Mitigation: one `ForProfile` scope applied through a trait, and a test per personal endpoint.
- **Name clash** with install profiles (`PROFILE=control|standard|full`, `App\Domain\Profile\Profile`). Use a different word in code (`Listener`, `Owner`, `Household member`) or accept the two meanings; decide before phase 1.
- **Spotify Development Mode** caps users per Client ID; many profiles may not all be able to connect.
- **Open by URL** exposes exposed libraries to anyone who can reach the server; no authentication on that path by choice.
- **Dedup by hash** only catches byte-identical files; different encodings stay separate files (but one track).
- **Pi (Control profile):** has no library, so none of this runs there; the profile chooser must not appear.

## Tests

Unit: ownership add/remove, last-owner deletion, dedup on upload, guest write rejection, PIN hash and rate limit. Feature: every personal endpoint with profile A, profile B and a guest; the migration up and down; `exposed` filtering of `library-export` and `/stream`; copy of a duplicate adds only a link. Architecture: a test that fails when a personal query bypasses the scope.

## Open decisions

1. A track owned by several profiles: shown **once with an owner list** (leaning) or once per owner.
2. Deleting a profile: its library goes to a shared **House** owner, or is deleted (with a confirmation that names the number of files that would go).
3. Workstream 2: keep admin-token pairing for file and analysis import, or use the open-by-URL connection for both.
4. Guest playback: leaves no history (leaning).
5. Unowned scan results: a location's `profile_id`, or an automatic "House" profile.
6. The word for the thing in code, given the install-profile clash.
7. Whether favorites and wants of one profile can be seen by others (read-only) or are fully private (leaning fully private).
