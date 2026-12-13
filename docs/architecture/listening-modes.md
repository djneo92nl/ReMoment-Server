# Listening modes

The listening modes (Focus, Party, Sleep, Workout and more) are **mood playlists**: smart playlists with `kind = mood`, see [moods.md](moods.md). `App\Domain\Library\ListeningModes` only reads them for the older shapes: `GET /api/library/listening-modes`, `POST /api/devices/{id}/library/play-listening-mode` and the *Listening modes* row of `/library`.

## Code

- `ListeningModes::all()` (key, id, name, description, icon, color, refresh, definition, from the mood playlists), `find()`, `keys()`, `available()` (the moods with at least `MIN_TRACKS` = 5 matching tracks and their counts, cached 10 minutes per set of rules) and `tracks($key, $device?)` (a query in the mood's own sort, capped at its limit, narrowed to what the device can play with `LibraryPlayback::playableTracks`). The key of a seeded mood is its slug (`focus`), of one made by hand its playlist id.
- `customTracks()` plays a custom sound filter: random, at most `LIMIT` = 100.
- The thresholds of the catalogue are in [moods.md](moods.md).

## Where it shows

- Library page (`/library`): a *Listening modes* row of buttons that play on the player pinned in this browser (`POST /library/listening-modes/{mode}`). Only in the Local scope, because only own files are analysed, and left out while no mood has enough tracks.
- API: `GET /api/library/listening-modes` and `play-listening-mode` (`docs/api/library.md`). A client should prefer `GET /api/library/playlists?kind=mood` and `play-playlist`.

## Camelot and dynamics

`App\Domain\Analysis\Camelot` turns `file_analyses.key` + `mode` into the Camelot wheel code (`8A` = A minor, `8B` = C major) and lists the codes that mix well with one (same, one step either way, the relative key). It is shown as `camelot` in `Track::sound()` and is the smart field `camelot`. The smart fields `plr` (true peak minus integrated loudness) and `loudness_range` read columns that already exist; nothing needs a re-analysis.

## Tests

`tests/Unit/CamelotTest.php`, `tests/Feature/Library/ListeningModesTest.php` (fields, each mode, the 5-track floor, both endpoints, the Library page).
