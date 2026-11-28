# v2.0 scope and roadmap

Status: **list started 2026-11-23, workstream 1 built 2026-11-28 (backend, no UI); open decisions answered 2026-11-28 (see the end of this file).** The v1.0 list is [v1-roadmap.md](v1-roadmap.md) and stays the map for 1.0 and 1.x; this is the separate list for 2.0. An item is added here when it is wanted but does not belong in 1.0 or 1.x. Detail lives in the per-system doc each row links to; this is only the map.

Effort: S = days, M = 1–2 weeks, L = several weeks. Priority is **proposed** until the owner confirms it (no Must/Should split yet: 2.0 has no release criteria written).

## Theme

**The local library becomes the single source of truth, and knowledge and files move freely in and out of it:** in from a DLNA server or another ReMoment server (with everything that server already computed), out to any DLNA client without the app. And the library gets owners: every person has a personal library on the same server, other libraries (local or on another ReMoment server) are browsable.

## Overview

| # | Workstream | Effort | Depends on | State | Plan |
|---|---|---|---|---|---|
| 1 | Import from a DLNA server into the local library (picks the original `res`, tag fallback from DIDL, shared acquire pipeline `AcquireFile` + `import_items`, pre-flight with sizes and free space, per server/folder/album, REST + MCP + Artisan) | S–M (1–2 days) | file storage (`LibraryFiles::upload`), DLNA scanner | **built 2026-11-28** (no web UI yet, unverified on hardware) | first |
| 2 | Import from another ReMoment server: files plus the metadata, MBIDs, lyrics, `file_analyses` results and embeddings it already computed; peers paired once with the admin token, `library-export` API on the source, apply gated on the file's sha256 and matching model versions, incremental by cursor, playlists (favorites, wants and play history optional) | M–L (4–6 days) | 1 (pipeline), `server_id` in `GET /api/info` | **built 2026-11-29** (CLI only: source export API, approval handshake, `peer:add`, `library:import-peer`; no web UI, REST, MCP or playlists yet; unverified between two servers) | second |
| 3 | ReMoment as a DLNA MediaServer: SSDP announcer (`dlna:serve`, host networking), device description, ContentDirectory (`Browse`, later `Search`), ConnectionManager, object tree (Artists, Albums, Genres, Playlists, Recently added, Rediscover, Random) of the local files only, optional live Spotify-stream entry | M (3–5 days plus real-device testing) | none (independent of 1 and 2) | **C1-C2 built 2026-11-28** ([dlna-server.md](dlna-server.md); Search, shelves, quirks and the hardware pass still to do) | third |
| 4 | Multi-user libraries: profiles as library owners (separate from the admin gate), one file stored once with many owners (sha256) so a duplicate upload only adds an ownership link, per-user playlists/wants/favorites/history/stats/Spotify and Last.fm connections/queue attribution, browsing other local libraries, an "expose to other servers" switch per library, remote libraries as a browse/stream/copy source | L (several weeks) | 2 (peer connection, sha256 dedup, `server_id`); migration of the existing library | plan written 2026-11-23 ([multi-user.md](multi-user.md)); **phase 1 (owners, chooser, middleware) and most of phase 2 (ownership links, upload claims, adopt) built 2026-11-29**, nothing filtered yet | proposed fourth; the 2.0 headline |

| 5 | Generated playlist covers: a deterministic prompt builder (playlist data → mood/genre tags → a shipped **default scene table** → image prompt), a procedural fallback renderer, an optional local image model on a Mac node (new role `artwork`, job `artwork.generate`), and an export/import of the mapping so an owner can have a hosted LLM extend it | M–L (2–4 weeks) | none for phases 1–2; the node framework for 3 ([node-agent.md](node-agent.md)); `PlaylistArtwork` | plan written 2026-11-24; **phases 1, 2 and 4 built 2026-11-29** ([playlist-covers.md](playlist-covers.md)); experiments run on one Mac | proposed fifth; independent of 1–4 |

Workstreams 1–3: full design, phases, risks, tests and the seven open decisions: [import-and-dlna-server.md](import-and-dlna-server.md).

## Order and dependencies

1 → 2 share the acquire pipeline (stream into `LibraryFiles::upload`, `import_items` as the report and resume point, the pre-flight), so 1 is built first even when 2 is what is wanted. 3 needs neither and can run in parallel or first if apps-less DLNA clients (B&O, Sonos, TVs, hi-fi streamers) matter more than importing.

Workstream 4 builds on 2: the peer connection, the sha256 identity and the incremental fetch are reused for "browse another server's library" and "copy a track into my library". Its first phases (profiles, ownership, per-user data) do not need 2 and can start earlier.

Workstream 5 (generated playlist covers) is independent of 1–4: its phases 1–2 need nothing new and can be built at any time; phase 3 reuses the node framework. If workstream 4 lands, covers follow the per-profile playlists.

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

## Workstream 5: generated playlist covers (decisions of 2026-11-24)

Agreed in conversation with the owner. Today a playlist cover is a 2×2 mosaic of its albums' covers (`PlaylistArtwork`, `PlaylistCompositeRenderer`, [reference/architecture.md](../reference/architecture.md)). This adds an optional generated cover with the same pseudo-URL and `ProcessArtwork` path. Mosaic stays the default; a per-playlist `cover_style` (`mosaic` | `generated` | `own`) chooses.

### What the experiments showed (2026-11-24, one Mac, nothing here is built)

- **Engine tried:** Z-Image Turbo through `mflux` 0.24.0 (MLX), 8-bit, 1024², 9 steps, on an M5 Pro with 48 GB. About **1 minute per cover**, **26 GB peak** MLX memory, **31 GB** of weights in the Hugging Face cache; the first run took 14 minutes because of the download. FLUX.2 and Qwen-Image are also in mflux and were **not tried**; a larger model may close the gap to the hosted ones (ChatGPT's covers had more depth and detail).
- **A concrete scene beats mood words.** "A dusk sky, a distant glowing city or highway horizon" gave a good cover (Spotify playlist *Anemoia*); "relaxed, wistful, mixed major and minor" gave a bland gradient (smart playlist *Test*, 49 analysed tracks). Mood alone is not enough; the prompt needs an object or a place.
- **Instruments and objects in the prompt are drawn literally** (a prompt naming trumpet, bass and piano gave a photo of them). Describe the scene and the era, not the instruments.
- **The model ignores "no text".** A playlist name in the prompt is written into the image, sometimes twice, sometimes with an invented subtitle. The owner **likes the title in the image** (see the open decision on who draws it).
- **Data quality decides the result.** A smart playlist with 1 analysed track (`mood is happy`) gave a generic confetti cover; random-50 gave a gradient. Spotify playlists have no analysis data, only artists and years; with well-known artists the scene was easy to pick.
- **Vocabulary is small.** The analysis has **7 mood tags** (party, aggressive, relaxed, electronic, acoustic, sad, happy) and **51 distinct genre tags** in a library of 79 analysed files; the free-form `genres` table has 1,740 entries (file tags and Spotify). The mood/genre vocabulary of the analysis model is a closed list; the free-form genres are not.

### Design

- **No LLM on the request path.** The server builds the prompt itself: a **signature** (dominant mood tags, genre tags, mean BPM, arousal, valence, major/minor share, year range, top artists) → a **scene table** → a prompt. Compose, do not cross: one small table for moods (palette, light, energy) and one for genre **families** (a concrete scene and a style each), combined at prompt time. Roughly 7 mood entries and about 30 genre families, so a few hundred rows at most, not a table of mood × genre pairs. Free-form genres point to a family through an alias list.
- **A default table ships with the app.** It is written **once at development time** (by an LLM, reviewed by hand, committed as data, for example `resources/cover-scenes.json` or `config/`), covering the closed analysis vocabulary plus the common free-form genres. Most owners never need more.
- **Owner extension, no API key:** `artwork:mapping-export` (and a button under Settings) writes a text file: the instructions, the exact JSON schema to answer with, and **only the vocabulary** (tags and genres with counts). No track titles, no history; artist names only if the owner ticks it. The owner pastes it into a hosted LLM of their choice and imports the JSON answer. The import is **validated against the fixed schema** (a scene string, an optional palette of hex colours, a style string, each length-capped; unknown keys dropped) and stored as data. It is only ever used to build an image prompt, never executed or trusted as an instruction; it overrides the shipped default per key and can be reset.
- **Spotify playlists** have no analysis tags: use the top artists' genres mapped through the same families. *Unverified:* whether the server keeps artist genres for Spotify artists; the `genres` table suggests some, and phase 5 starts by checking this.
- **Procedural fallback** (no model, no network, every profile that has the library): a gradient or shape renderer seeded by the signature hash, palette from mood and energy, drawn in `PlaylistCompositeRenderer`'s GD/Imagick style. It is what a playlist shows until a model result exists, or when no node is available. A first sketch (blurred colour blobs, name drawn on top) looked clean but generic; it needs more shape variety before it ships.
- **Cache key:** `remoment:playlist-gen/v{n}/{hash}` (procedural) and `remoment:playlist-ai/v{n}/{hash of signature + prompt + model + seed}` (model), run through `ProcessArtwork` (baseline JPEG, proxy; the web UI never shows an original URL). The hash changes when the signature changes, not on every added track (bucket the numbers); a "new seed" button adds a seed to the hash.
- **Generator interface:** `PlaylistCoverGenerator` with two implementations, procedural and node. Generation is a queued job, never inline.

### The model runs on a node (role `artwork`)

The Mac pulls jobs, so the server never has to reach it, a sleeping or absent Mac only delays the cover (the procedural one stays), and the approval and role switch are the gate, like `ripper` and `line-in` ([node-agent.md](node-agent.md)).

- New role `artwork` in `App\Domain\Node\NodeRoles`; capabilities `{ engine, model }`; role state in the heartbeat (`busy` while generating).
- Job type `artwork.generate` in the closed `NodeJobs::TYPES` list with a validator on both sides. Params are typed: `playlist_id`, `prompt` (built by the server, length-capped), `seed`, `size`. One running job per role, a long deadline, no automatic retry. No job param is ever a path, command or engine setting.
- The **engine is the node's own config** (a local HTTP endpoint such as Draw Things or ComfyUI, or the `mflux` CLI run with an argument array), never a job param. First candidate: the one tried above.
- **Upload:** a node route, like `POST /api/nodes/files` for the ripper, accepted only while the node holds an `accepted` or `running` `artwork.generate` job; the server re-encodes and runs `ProcessArtwork`. The node never holds an admin token.
- **Hardware floor:** the model needs about 26 GB, so this is for a Mac with 32 GB or more (a 4-bit run might lower it; not tried). Not for the Pi (Pi 2/3 stays the floor for the server itself).
- The macOS node has no installer or launchd unit today (a binary run from a terminal; `line-in` already has a Mac path through AVFoundation). A launchd unit is a separate piece of work. Everything here stays **unverified on hardware** until run with a real node.

### Profiles

Standard and Full only. Gate the prompt builder entry points, the `artwork` role's job type and any settings entry with `Profile::allows('library')`; Control has no library and no covers to generate. A new queue worker or scheduled task is gated too (a test fails for an ungated task).

### Phases (proposed)

1. **Prompt builder and default table.** `CoverSignature` (from analysis tags, BPM, arousal, valence, years, top artists), `CoverPrompt` (tables → prompt), the shipped default data, unit tests on fixed signatures (pure, no model). Check the free-form genres in a real library for coverage and write the alias list.
2. **Procedural renderer** behind `PlaylistCoverGenerator`, `cover_style` on playlists, the pseudo-URL, `artwork:prerender`/`backfill` integration, `PlaylistArtwork::VERSION` bump, web UI choice in the playlist editor (Blade/Livewire, read `DESIGN.md` first).
3. **Node role `artwork`:** role, job type, node upload route, the Go handler and engine adapter in `node/`, fake-engine tests on both sides, fallback to procedural, admin UI for the role.
4. **Mapping export/import:** command and Settings button, schema and validator, import with reset, docs for the owner ("paste this into your LLM").
5. **Spotify playlists:** artist genres to families, signature without analysis data.
6. **Docs, OpenAPI and MCP:** a doc in `docs/architecture/` (split out of this section), a line in `docs/INDEX.md`, `openapi.yaml` for any API field (`cover_style`, regenerate), and an MCP tool or extension for the playlist tools.

## Rules that carry over from 1.0

- Own files only: Spotify is never imported or re-served; DLNA is never "local" until its files are imported.
- No accounts: peers pair by the approval handshake and get an ordinary admin token, nothing new is guest-accessible beyond what the REST API already is. **Workstream 4 (applied 2026-11-29, CLAUDE.md "Auth Model" and the memory are rewritten):** library owners ("profiles" in the UI, `LibraryOwner` in code) are not accounts: no registration, no roles, no password beyond an optional PIN, and they never grant admin rights; the admin gate stays separate.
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

Open for workstream 5 (generated playlist covers):

- **Who draws the title?** The owner likes the title the model wrote into the image, but a model can misspell or double it (seen: a title twice, an invented subtitle). Options: let the model write it once with a stated placement and style; draw it in the renderer over a text-free image; or offer both as a setting. Needs more playlists and seeds to judge, especially long and non-English names.
- **Which model is the default?** Z-Image Turbo worked and is fast; FLUX.2 and Qwen-Image are untried. Decide after a comparison on the same prompts and several seeds each.
- **Where does the default table come from, and who reviews it?** Written once with an LLM at development time and reviewed by hand; the review rule and the update path (a new table version without wiping the owner's imported entries) are not decided.
- **Artists in the prompt?** Naming artists steered the mood but invites likeness and refusal problems on hosted models and was not clearly better than scene words. Leaning: not in the prompt, only used to find the genre family.
- **Does the mapping export include artist names?** Default off; the owner may tick it.
- **When is a cover regenerated?** On a signature change only (bucketed), or also on demand; and does a changed playlist keep the old cover until the new one exists? Leaning yes.
- **A local LLM on the node** (to write scenes from the same facts) as an upgrade over the table: not planned, not tried.

## Decisions of 2026-11-28

Answered by the owner; these replace the proposals above. First build: workstream 1.

**Workstreams 1–3** (numbers from [import-and-dlna-server.md](import-and-dlna-server.md#open-decisions-need-the-owner)):

1. DLNA source stays **linked** after import ("move" is an explicit option).
2. **Transcode-only sources are accepted** (not skipped; reverses the proposal).
3. Play history, favorites and wants import **off** by default.
4. Older analysis version with the same model name: **apply and record the version**.
5. Pairing is an **approval handshake** (the source's admin approves a client request), not a typed password. Needs an approval UI on the source; this also answers workstream 4 decision 3.
6. `dlna:serve` is its **own supervisor program** on host network.
7. **No** live-Spotify entry in the DLNA tree.

**Workstream 4** ([multi-user.md](multi-user.md#open-decisions)):

- **Direction confirmed:** profiles are library owners (no registration, roles or password; optional PIN; admin gate stays separate). CLAUDE.md's Auth Model and the no-accounts memory are rewritten when W4 starts.
- A track owned by several profiles shows **once with an owner list**.
- Deleting a profile hands its library to the shared **House** owner.
- Guest playback **keeps history** (reverses the leaning "no"); where it is stored is not decided yet. Favorites and wants stay **fully private** per profile.
- Unowned scan results go to an automatic **House** profile. Code term: **Owner** (`LibraryOwner`), to avoid the clash with the install `Profile`.

**Workstream 5:**

- Title drawing: **decide later** (needs more seeds and non-English names).
- Artists are **not in the prompt**; the mapping export **excludes artist names** unless the owner ticks it.
- Regenerate on a bucketed signature change **and on demand**; the old cover stays until the new one exists.
- Default model **Z-Image Turbo**, compared with FLUX.2 / Qwen-Image later. The shipped scene table is LLM-written, hand-reviewed and versioned so owner imports survive an update.
