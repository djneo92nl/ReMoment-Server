# Generated playlist covers

Workstream 5 of [v2-roadmap.md](v2-roadmap.md) (design and experiments are in that file). Today a playlist cover is the 2×2 mosaic of its albums' covers (`PlaylistArtwork`). This adds an optional generated cover. **Phase 1 is built (prompt builder and scene table); nothing draws an image yet.**

## Phase 1: signature, scene table, prompt (built)

| Piece | What |
|---|---|
| `App\Domain\Artwork\Cover\CoverSignature` | From a playlist's analysed tracks: dominant mood and genre tags (shares rounded to quarters, three names), mean BPM (nearest 10), arousal and valence (fifths), major share, decades, top artists, free-form genres. `forPlaylist()`, `build()`; `mood()`, `family()`, `era()`; `hash()` over the resolved inputs (mood, family, era, bpm, arousal, valence, major; **not** artist names), so an added track of the same character keeps the hash. A playlist of thousands is described by a sample of 300 tracks. |
| `resources/data/cover-scenes.json` | The default table: **7 moods** (the closed vocabulary of the analysis model: party, aggressive, relaxed, electronic, acoustic, sad, happy; each light, colours, energy) and **29 genre families** (a concrete scene, a style, genre aliases) plus a fallback family. Written once at development time, to be reviewed by hand. No instrument or object a model would draw literally (a test checks this). |
| `CoverScenes` | Loads the table, merges the owner's overrides (setting `cover_scenes_override`, per key; `reset()`), resolves a genre name to a family (exact alias, else the longest alias it contains: "Indie Rock" is `alternative`, not `rock`). |
| `CoverPrompt::build()` | Scene + light + colours + mood energy + era look + style + "square album cover, centred composition, no lettering"; at most 600 characters. No artists, no playlist title (who draws the title is an open decision), no LLM. `CoverPrompt::VERSION` goes into the cache key of a generated cover. |

Family choice: analysis genre tags first, then the free-form genres (file tags and Spotify's); the family with the most share wins. A Spotify playlist has no analysis, so it relies on artist genres; **unverified** whether the server keeps genres for Spotify artists (phase 5 starts there).

## Not built yet

Phase 2 procedural renderer, `cover_style` on playlists, the pseudo-URL and cache keys, the web UI choice; phase 3 the `artwork` node role and job; phase 4 mapping export/import with its validator; phase 5 Spotify playlists; phase 6 OpenAPI and MCP. See the phases in [v2-roadmap.md](v2-roadmap.md#phases-proposed).
