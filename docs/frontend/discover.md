# Discover hub (`/library/discover`)

The page that gathers what the library suggests next, built from the same sections as [`GET /api/library/discover`](../api/discover.md). Part of the library (Standard and Full; the analysis parts only in Full). A chip on `/library` and a *Discover* entry under Library in the menu lead to it.

## Code

| Piece | Role |
|---|---|
| `Domain\Library\Rediscover` | The six rediscover shelves, one aggregate query each over `plays` (see the API doc for the rules). `select()` returns ids with the numbers behind the reason and keeps them `discover.cache_seconds`. |
| `Domain\Library\Discover` | `sections($hidden, $only, $limit, $catalogue, $seed)`: the rediscover shelves plus `new_releases` (`CatalogueItems::newReleases`), `mixes_well` (`MixesWith` from the analysed track played last), `listening_modes` (`ListeningModes::available`) and `random_albums`; items shaped like the API (`ApiItems`) plus a `reason`; empty sections dropped. The one source of the API and the page. |
| `Api\DiscoverController` | `GET /api/library/discover`: validation, scope and client, calls `Discover::sections`. |
| `Livewire\DiscoverHub` + `livewire/discover-hub.blade.php` | The page. Renders every section **by its `kind`**, so a new section needs no change here. |
| `config/discover.php` | Every threshold: items per shelf, stale days, minimum play days / plays, the on-this-day window, new-release days, seed window of `mixes_well`. |

## What the page shows

In order: the rediscover shelves (*Forgotten favorites*, *You used to play these*, *Around this day*, *Artists you left behind*, *Songs you loved*, *Not played in a year*), *Mixes well with {track}* (Full), *Because you played {track}* (Full, never the same track as *Mixes well*), *Listening modes* (Full), *Picked for you* and, last because it is the least interesting, *New from your artists* (catalogue cards, linking to the artist page where the Discography card offers Want, Add and Play). A section with nothing is not drawn; with nothing at all the page says "Nothing to rediscover yet".

- **Albums and artists** are `<x-shelf>`s of `<x-media-card>`s with the shelf's one-sentence `subtitle` under its heading and the item's `reason` as the card's third line (`note`); a round cover for artists; quick play on the pinned player (`albums.play`, `artists.play`).
- **Songs** are the compact rows of the *Recently played* block of `/library` (artwork, title, artist, the reason in muted text, play on hover and always on touch); play goes to the player pinned in this browser through `LibraryPlayback::playTrack`, or says "Pick a player in the bar below first".
- **Listening modes** are the pill buttons of `/library` posting to `library.listening-modes.play`.
- **Picked for you** has *Another pick*, which only changes the seed of this shelf (a Livewire call), so the other shelves stay as they are.
- Scope: the leading source (`?scope=` overrides, as on `/library`); the picks of Mixes well and the modes read the Local files, which are the only ones analysed.

Shelves use `<x-shelf subtitle>` and `<x-media-card note>`, two optional props added for this page ([components.md](components.md)). No new element otherwise (DESIGN.md §7).

## Hiding albums

- **By hand**: every album card on the hub has an eye-slash button (on hover, always on touch) that calls `DiscoverHub::hideAlbum`; the album page has the same eye toggle next to the heart (`POST /albums/{album}/discover-hidden`, which also shows it again). Stored household-wide as `albums.discover_hidden_at`, like a favorite; the album stays in the library, search and on its own pages. Only the web UI has this for now, no REST endpoint.
- **Automatically**: `discover.seasonal` in `config/discover.php`. An album whose name contains a term (christmas, xmas, kerst, weihnacht …) or that has a genre (Christmas, Holiday) is left out of Discover except from 20 Nov to 6 Jan (`from`/`to` are MM-DD and may wrap the new year). Empty the list to turn it off; add a season (Halloween …) by adding an entry.
- `Domain\Library\DiscoverFilter` applies both to the rediscover shelves, the daily mix and *Picked for you*; the tracks of a hidden album are left out of the track shelves of those too. *Mixes well* and *Because you played* (shared with the track page) do not filter yet.

## Shelves without play history, the daily mix and similar tracks

- **Buried treasure, Deep cuts, Released on this day** are `Rediscover` shelves like the others, but they need no history, so a new or imported library is not empty. Picks are a seeded shuffle of the date (`Rediscover::dailyShuffle`): the same all day, new tomorrow. Details and thresholds: [the API doc](../api/discover.md), `config/discover.php`.
- **Your daily mix** (`Domain\Library\DailyMix`) is the first track shelf. It alternates songs you loved, deep cuts and one track of buried-treasure albums; the shelf has a *Play today's mix* button (`DiscoverHub::playDailyMix`, on the pinned player) and the API `POST /api/devices/{id}/library/play-daily-mix`.
- **Artists you don't have yet** (`suggested_artists`, kind `external_artist`, `Domain\Catalogue\SuggestedArtists`, [streaming-discovery.md](../architecture/streaming-discovery.md)): round cards of artists the library lacks. A card opens the artist's Spotify page and its play button plays the artist there (`external.artist.play`); without a Spotify match or connection it links to Last.fm and has no play button. The eye-slash button is "Not interested" (`DiscoverHub::dismissArtist`).
- **New from your artists** (`new_releases`): a card opens the album's Spotify page when Spotify has it, else the artist page (`CatalogueItems::albumUrl`, shared with the Discography card).
- **Because you played X** (`similar_tracks`, Full with embeddings) is `SimilarTracks::items()` for the track with an embedding played last; the slot that was marked in `Discover::sections()` is filled.

## Tests

`tests/Feature/Library/DiscoverTest.php`: each query on SQLite (thresholds, favorites against listening, the one-day album, on this day with the window, the leap day, plays without a track, the scope), the cache, the fixed query count however many items there are, the API (sections, empty ones left out, validation, seed, new releases and the client token, mixes, profiles), the MCP tool and the page (render, empty, play, another pick, nav and chip).
