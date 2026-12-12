# Generated playlist covers

Workstream 5 of the [2.0 roadmap](v1-roadmap.md#part-2-20-scope-and-roadmap) (design and experiments are in that file). Today a playlist cover is the 2×2 mosaic of its albums' covers (`PlaylistArtwork`). This adds an optional generated cover. **Phases 1, 2 and 4 are built (prompt builder, scene table, procedural renderer, `cover_style`, mapping export and import); the node role and the model are not.**

## Phase 1: signature, scene table, prompt (built)

| Piece | What |
|---|---|
| `App\Domain\Artwork\Cover\CoverSignature` | From a playlist's analysed tracks: dominant mood and genre tags (shares rounded to quarters, three names), mean BPM (nearest 10), arousal and valence (fifths), major share, decades, top artists, free-form genres. `forPlaylist()`, `build()`; `mood()`, `family()`, `era()`; `hash()` over the resolved inputs (mood, family, era, bpm, arousal, valence, major; **not** artist names), so an added track of the same character keeps the hash. A playlist of thousands is described by a sample of 300 tracks. |
| `resources/data/cover-scenes.json` | The default table: **7 moods** (the closed vocabulary of the analysis model: party, aggressive, relaxed, electronic, acoustic, sad, happy; each light, colours, energy) and **29 genre families** (a concrete scene, a style, genre aliases) plus a fallback family. Written once at development time, to be reviewed by hand. No instrument or object a model would draw literally (a test checks this). |
| `CoverScenes` | Loads the table, merges the owner's overrides (setting `cover_scenes_override`, per key; `reset()`), resolves a genre name to a family (exact alias, else the longest alias it contains: "Indie Rock" is `alternative`, not `rock`). |
| `CoverPrompt::build()` | Scene + light + colours + mood energy + era look + style + "square album cover, centred composition, no lettering"; at most 600 characters. No artists, no playlist title (who draws the title is an open decision), no LLM. `CoverPrompt::VERSION` goes into the cache key of a generated cover. |

Family choice: analysis genre tags first, then the free-form genres (file tags and Spotify's); the family with the most share wins. A Spotify playlist has no analysis, so it relies on artist genres; **unverified** whether the server keeps genres for Spotify artists (phase 5 starts there).

## Phase 2: procedural cover and cover_style (built)

| Piece | What |
|---|---|
| `playlists.cover_style` (`mosaic` default, `generated`, `own`) and `cover_seed` | Migration `add_cover_style_to_playlists`. `PlaylistArtwork::choose()` answers the generated cover for `generated` (`from: "generated"`), the playlist's own image for `own`, the mosaic otherwise; a partial select without the columns stays the mosaic. The mosaic is unchanged, so `PlaylistArtwork::VERSION` is not bumped. |
| `GeneratedCover` | The pseudo URL `remoment:playlist-gen/v{n}/{md5 of the parameters}` (mood, family, era, bpm, arousal, valence, seed) and the one JSON string ProcessArtwork carries as `sources`; `matches()` recomputes it. The signature is bucketed, so the cover is redrawn when the playlist's character changes, not per added track (`cover-params:{id}:{seed}` is cached for 10 minutes). |
| `ProceduralCoverRenderer` | No model, no network, no font: a seeded gradient in the mood's palette and a few soft shapes of the family's kind (`horizon`, `rings`, `beams`, `stripes`, `peaks`, `grid`, `blobs`, from `resources/data/cover-scenes.json`), drawn at 256 px with GD and scaled to 1024, so it is soft. Deterministic. **No title is drawn**: who draws it is still an open decision. This is a first sketch and, as the first experiment said, looks clean but generic. |
| `ProcessArtwork` | Handles the generated URL like the mosaic (baseline JPEG proxies, backgrounds, colours, `ArtworkCache`); a URL without its matching parameters is skipped. |
| Choosing | Web: a "Cover" select (and "Another variant") on the playlist page; REST `PUT /api/library/playlists/{id}/cover { style, new_seed }` (open like playlist editing, OpenAPI `setPlaylistCover`); MCP `manage_playlist` action `set_cover`. `PlaylistEditor::setCoverStyle()` is the one implementation. |

## Phase 4: mapping export and import (built)

The owner extends the table without an API key on the server. `php artisan artwork:mapping-export [--out=file] [--with-artists]` writes a text file: the instructions, the exact JSON schema to answer with, the rules (concrete scene, no instruments, no people or text) and **only the vocabulary**: mood and genre tags with the number of analysed files, the free-form genres with their track counts. No track titles, no album names, no history; artist names only with `--with-artists`. The owner pastes it into a hosted LLM and saves the answer; `php artisan artwork:mapping-import <file> [--merge]` validates and stores it (`--reset` goes back to the shipped table).

`CoverMappingExchange::import()` is the only door and treats the answer as data for an image prompt, never as an instruction: it takes the JSON object (a code fence or a sentence around it is fine), keeps only the schema (mood keys of the closed vocabulary with `light`, `colors`, `energy`, three `#rrggbb` palette colours; at most 60 families with a lowercase slug key, `scene`, `style`, a `shape` from a fixed list, up to 30 genre aliases), strips markup and control characters, caps every text at 160 characters, drops everything else and lists what it dropped. A new family needs a scene; an existing key may change single fields. It overrides the shipped default per key (`CoverScenes::table()`), replacing an earlier import unless `--merge`. There is no web button or REST route yet.

## Not built yet

Phase 3 the `artwork` node role and job; phase 5 Spotify playlists; phase 6 OpenAPI and MCP. See the phases in [v1-roadmap.md](v1-roadmap.md#phases-proposed).
