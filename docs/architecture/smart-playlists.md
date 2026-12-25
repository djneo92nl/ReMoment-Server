# Smart playlists

A smart playlist (`playlists.source = 'smart'`) selects its tracks from the library by **rules** instead of by hand. The selection is written to `playlist_track`, so playing it (web, `POST /api/devices/{id}/library/play-playlist`), the playlist API, artwork covers and "recently played" treat it like any other playlist. It is global like every playlist (no per-user lists).

## Storage

`playlists.rules` (JSON) and `playlists.refreshed_at`:

```json
{
  "match": "all",
  "rules": [
    { "field": "decade", "operator": "is", "value": "1990" },
    { "field": "last_played", "operator": "not_within", "value": 90 }
  ],
  "sort": "random",
  "limit": 50,
  "refresh": "daily"
}
```

`match` is `all` (AND) or `any` (OR). `limit` is a **cap, never a target**: 1–4000 (default 50), fewer matches give a shorter list (`playlist_track` is unique per track, so a track is never repeated to fill it up); `null` is no limit, held to 4000 so a speaker's queue stays sane. `refresh` is `daily` (default) or `on_play`: the daily job always re-selects, `on_play` also does it each time `LibraryPlayback::playPlaylist` starts the playlist, so a random playlist is a fresh pick per play and stores what played. Sorts: `random`, `recently_added`, `most_played`, `least_played`, `last_played`, `newest`, `oldest`, `name`. At most 12 rules.

## Code

- `App\Domain\Library\SmartPlaylist\SmartFields` — the registry of fields. Each is a `SmartField` (key, label, type `select|number|text|bool`, operators, options, and an `apply` closure that adds the conditions to a `tracks` query). **To add a field** (a mood, an energy estimate, …) add one entry to `SmartFields::build()`; the editor and the builder pick it up.
- `SmartPlaylistBuilder` — `normalize()` (drops unknown fields/operators and unusable values; what is stored), `query()` (all matches), `count()`, `tracks()` (sorted and limited), `preview()`, `refresh(Playlist)` (rewrites `playlist_track` in one transaction, idempotent apart from random order).
- `SmartPlaylistDescriber` — the rules for the API (`GET /api/library/playlists/{id}`: `smart`, `rules`, `rules_summary`): each rule as a phrase from the `SmartFields` labels ("Genre is Rock"), joined with and/or. A new field needs no change here.
- `App\Livewire\SmartPlaylistEditor` — the rule editor on `/playlists/{id}` with a live match count and a sample of tracks; saving normalizes the rules, refreshes the playlist and reloads the page.
- `php artisan playlists:refresh-smart [--playlist=ID]`, scheduled daily, so `last_played`, `added` and random lists stay current.

## Moods

A smart playlist with `kind = mood` is a **mood**: always read from the Local library (`SmartPlaylistBuilder::MOOD_SCOPE`, the sound fields only exist for own files), shown on the clients' Moods shelf, with an `icon` and `color` key. See [moods.md](moods.md).

## Fields

| Field | Looks at |
|-------|----------|
| `genre` | canonical genre (`genreables`) of the track, its album or its artist |
| `decade`, `year` | `albums.released_at` (undated albums never match a decade/year; `is not` includes them) |
| `artist`, `title` | name contains / does not contain |
| `country` | `country` metadata of the artist or album (MusicBrainz) |
| `label`, `release_type` | album metadata (MusicBrainz) |
| `tag` | `tags` metadata (MusicBrainz tags, earlier ones from Last.fm) of the track, album or artist |
| `source` | available from `dlna` / `spotify` (`LibrarySources::availableFrom`) |
| `favorite` | the album or the artist is favorited |
| `explicit`, `lossless` | track metadata (`explicit`, `mime_type` of FLAC/WAV/AIFF) |
| `duration` | track length in minutes |
| `plays`, `skips` | counts from `plays` |
| `last_played` | played / not played in the last N days (never played counts as "not") |
| `added` | added to the library in / not in the last N days |

Computed from the own audio files (`file_analyses` of the track's primary file, see `docs/architecture/audio-analysis.md`; a track without an analysed file never matches a positive rule, while `is not` / `no` rules do match it):

| Field | Looks at |
|-------|----------|
| `bpm` | tempo, at least / at most |
| `danceability`, `energy`, `positivity` | 0–100 %, at least / at most (`danceability`, `arousal`, `valence`; energy and positivity need the ML tier of the Essentia sidecar) |
| `loudness` | integrated loudness in LUFS (negative numbers, e.g. -14) |
| `loudness_range` | EBU R128 loudness range in LU, at least / at most |
| `plr` | dynamics: true peak minus integrated loudness in dB (about 6–10 heavily compressed, 14+ dynamic), at least / at most; tracks without a true peak never match |
| `camelot` | the key on the Camelot wheel (`8A` = A minor, `8B` = C major); is / is not |
| `musical_key`, `mode` | key (C…B) and major / minor |
| `mood` | one of the classifier moods (happy, sad, aggressive, relaxed, party, acoustic, electronic) |
| `instrumental` | the classifier says instrumental |
| `transcode` | a lossless file whose spectrum suggests a lossy source (`lossless_suspect` at least 0.5) |
| `clipping` | the quality stage found flat, repeated peaks |
| `cutoff` | where the spectrum ends, in kHz, at least / at most (files with a cliff only) |

## Scope

Tracks are limited to what the leading source shows (`LeadingSource::defaultScope()` → `LibrarySources::tracks()`), and radio stubs are left out. A track available from a hidden source is still selected when it is available from another one. Changing the leading source shows in the lists at the next refresh.

## Web

`/library/tracks` uses the same rules to filter the whole library and can save the filter set as a new smart playlist (`App\Livewire\TrackBrowser`, `Domain\Library\TrackBrowse`; see `docs/frontend/library.md`).

`/playlists` has a "New smart playlist" button next to "New playlist" (`POST /playlists` with `smart=1`, which creates the playlist with empty rules and fills it). Smart playlists can be deleted; the tracks are not edited by hand.
