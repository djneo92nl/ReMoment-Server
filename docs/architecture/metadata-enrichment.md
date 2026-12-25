# Metadata enrichment

Tracks, albums and artists get extra data from outside services, stored in the polymorphic `metadata` table (key, value, type, source).

## Pipeline

`App\Domain\Library\Enrichment::queue($track)` queues one job per source that hasn't finished for the track:

| Job | Source | Writes |
|-----|--------|--------|
| `EnrichTrackMusicBrainz` | `musicbrainz` | track `mbid`, `isrc`, `mb_title`, `mb_artist`, `mb_year` (what MusicBrainz calls the recording: [suggestions.md](../api/suggestions.md)), `work_mbid`, `related_works` ([related-works.md](../api/related-works.md)), `credits` (producer, composer, performers … `[{role, name, detail?}]`); artist `mbid`; album `mbid` (only the release whose title is the album's). Queues the two jobs below |
| `EnrichArtistMusicBrainz` | `musicbrainz`, `wikipedia` | once per artist with an `mbid`: `genres` (curated, else top tags), `country`, `area`, `artist_type`, `begin_date`, `end_date`, `links` (official, wikidata, discogs, bandcamp, allmusic, lastfm, instagram … json); from Wikipedia (via the Wikidata id) `wikidata_id`, `wikipedia_extract`, `wikipedia_url` |
| `EnrichAlbumMusicBrainz` | `musicbrainz`, `wikipedia` | once per album with an `mbid`: `label`, `catalog_number`, `barcode`, `country`, `release_date`, `release_type` (album, ep, single …), `secondary_types` (json), `track_count`, `disc_count`, `release_group_mbid`, `genres`; fills `albums.released_at` when empty; Wikipedia summary of the release group; **when the album has no image** its front cover from the Cover Art Archive (queued through `ProcessArtwork`) |
| `EnrichTrackLyrics` | `lrclib` | track `lyrics_plain` (empty = none exist), `lyrics_synced`; then locally `lyrics_language` and a guessed `explicit` (source `lyrics`, [lyrics.md](../api/lyrics.md)) |
| `EnrichTrackSpotify` | `spotify` | track `spotify_popularity`, `explicit`, `isrc`; artist `spotify_id`, `spotify_popularity`, `genres` (only when MusicBrainz gave none). Spotify-source tracks, when connected |
| `EnrichArtistListenBrainz` | `listenbrainz` | artist `similar_artists` (names, closest first, at most 60); needs the MusicBrainz artist id |
| `FetchListenCounts` (one bulk job, not per record) | `listenbrainz` | artist, album and track `listenbrainz_listeners`, `listenbrainz_listens`, `tags`, `listens_checked_at`; see [below](#listenbrainz-instead-of-lastfm) |
| `EnrichArtistAudioDb` | `audiodb` | artist `images` (`{thumb, fanart, fanart2-4, wide_thumb, logo, banner}`), `mood`, `style`, `audiodb_bio`; needs the MusicBrainz artist id. TheAudioDB's public key `123` works (the old `2` answers 404 for everything now) (`AUDIODB_API_KEY` for a supporter key) |
| `EnrichAlbumAudioDb` | `audiodb` | album `mood`, `style`, `theme`, `rating` (0–10), `audiodb_description`; needs the release group id the album MusicBrainz job found |
| `EnrichAlbumDiscogs` | `discogs` | album `discogs_id`, `discogs_url`, `format`, `genres` (styles first), `credits` (`[{role, name}]`); only a search hit whose "Artist - Title" equals the album is used. Needs `DISCOGS_TOKEN`, skipped without |

- **Markers:** each job records `enriched_at` with its own source when it *finishes*. "No match" counts as finished; a rate limit or outage (HTTP 429/5xx) throws, so the job is retried (`maxExceptions` 3, within 12 h) without redoing the other sources. Tracks marked by the old single job (`enriched_at`, source `system`) count as done for every source.
- **Uniqueness:** every job is `ShouldBeUnique` per track/artist, so repeated queueing (many tracks of one artist, daily backlog runs) doesn't pile up duplicates.
- **Rate limit:** MusicBrainz allows about one request a second per IP and answers 503 to everything above it. Every `MusicBrainzClient` request, from any process (queue workers, the tag editor's lookup, the barcode lookup), waits for one shared slot 1.1 s apart (`MusicBrainzClient::waitForSlot()`: a cache lock plus the time of the next free slot). A 503 is retried twice (after 2 and 4 s) before it throws; the web UI then says MusicBrainz is busy (`MusicBrainzClient::failureMessage()`). The `musicbrainz` job limiter (1/s, `AppServiceProvider`) still spaces the MusicBrainz jobs so workers don't pile up behind the slot, but it counts jobs, not requests.
- **Chaining:** artist and album jobs are queued by `Enrichment::queueArtist()` / `queueAlbum()`, which only queue what is possible now (AudioDB needs MusicBrainz ids): from `Enrichment::queue($track)`, from the track MusicBrainz job once it found the ids, and from the album MusicBrainz job once it knows the release group. The `audiodb` and `discogs` limiters (`AppServiceProvider`) keep to those services' limits. Sources without credentials (Discogs token) are skipped everywhere, backlog included.
- **Tags vs genres:** MusicBrainz' free-form tags (read through ListenBrainz) are cleaned by `GenreNormalizer` and kept as `tags`; they become a record's genres only while it has none (`Enrichment::saveTags()`, also used for TheAudioDB's genre/style). A weak source never pollutes genres that MusicBrainz, Spotify or Discogs supplied.
- **Display priority:** artist bio is Wikipedia, then what Last.fm gave earlier, then TheAudioDB; album summary Wikipedia, then the earlier Last.fm text, then TheAudioDB.
- **Eligibility:** tracks without a real artist (empty or "Unknown Artist") are skipped.

## ListenBrainz instead of Last.fm

Since the first days of December 2026 Last.fm answers every read call (`artist.getInfo`, `getSimilar`, `getTopTracks`, `track.getInfo` ...) of a free API key with `403`, error 33 "Pro Required". Nothing is read from it any more; scrobbling stays ([lastfm.md](lastfm.md)). What it gave before (bios, album texts, similar artists, tags, counts) is kept.

- **Similar artists:** `Artist::similarArtists()` returns ListenBrainz' list, else the earlier Last.fm one.
- **Counts** (`App\Domain\Library\ListenCounts`): asked in bulk (50 ids a request) by MusicBrainz id, again after 30 days; at most 5,000 records of each kind a run. `ListenCounts::of()` gives listeners, plays and their source, always both from one service: ListenBrainz' when it has any, else the earlier Last.fm numbers. ListenBrainz has far fewer users, so the two are never compared; the *Most listened* sort uses ListenBrainz only.
- **Tracks by name:** MusicBrainz has several ids for one song and ListenBrainz counts under one of them. In a sample of 199 tracks of a real library 90 were counted by id. The rest is looked up by name in the artist's own song list, at most 400 artists a run (a sample of 6 artists matched 152 of 159 tracks).
- **Token:** that song list, also used for the popular songs on Spotify artist pages, refuses visitors without a user token (`401`). It is only called when a ListenBrainz token is set (Settings › Services, `LISTENBRAINZ_TOKEN`). Without one the popular songs come from a Spotify search. Saving a token makes the uncounted tracks due again.
- **Refusals:** any answer that is not a success throws, so the job is retried and nothing is marked as done. (The Last.fm jobs read the 403 as "nothing known" and marked records done without data.)

## Triggers

- Spotify import and play history queue a newly created track.
- A DLNA scan queues a batch of `Enrichment::SCAN_BATCH` (100) tracks at its end, so a first scan of a big library doesn't flood the (shared) queue.
- `php artisan library:enrich [--only=metadata|artist-images] [--limit=200] [--dry-run]` (scheduled daily; `artist-images` queues Spotify photos for artists without one, a connected Spotify account needed)  queues `FetchListenCounts` and the newest tracks still missing a source, any library source, and the artists and albums that have an `mbid` but no MusicBrainz details yet (this is how libraries enriched before the detail jobs existed get them). The backlog is worked off over several days.

Add a source: write a job with `EnrichesFromSource`, add its source constant and job to `Enrichment::trackJobs()`, and its marker check to `Enrichment::backlog()`.

## Tags from DLNA servers

`DlnaContentDirectoryClient` reads what a server sends in DIDL-Lite, and `DlnaLibraryScanner::storeTags()` keeps it as track metadata with source `dlna:{server_id}` (written only when new or changed, so rescans stay cheap):

| Key | From | Notes |
|-----|------|-------|
| `genres` (json) | `upnp:genre` | distinct, in order; track level, separate from the artist-level `genres` the genre pages use |
| `track_number`, `disc_number` | `upnp:originalTrackNumber`, `upnp:originalDiscNumber` | |
| `album_artist` | `upnp:artist role="AlbumArtist"` | stored only; the track's artist (`dc:creator`) still decides identity |
| `bitrate` (kbps), `sample_rate` (Hz), `bit_depth`, `channels`, `file_size` (bytes) | `<res>` attributes | UPnP gives `bitrate` in bytes per second; absent or zero values are skipped |
| `mime_type` | third field of `<res protocolInfo>` | e.g. `audio/flac` |

`dc:date` (`2011`, `2011-03`, `2011-03-15`) fills `albums.released_at` when the album has none.

## Canonical genres

Every source writes raw genre strings under the metadata key `genres` (artist, album and track level). `Enrichment::save()` hands them to `GenreSync`, which keeps them in the typed tables `genres` and `genreables` (morph: artists, albums, tracks; `position` = rank within the source, `source`).

- `GenreNormalizer` identifies a genre by a key (lower case, ASCII, `&` as "and", letters and digits only), so "hip hop", "Hip-Hop" and "hiphop" are one genre; the first display name seen wins unless an alias names one ("rnb" → R&B, "dnb" → Drum & Bass). Tags that aren't genres (nationalities, decades, "seen live", …) are dropped.
- Sync is additive: a genre keeps its best position across sources and never disappears because a source stops reporting it.
- `Artist/Album/Track::genres()` returns the names, best first. The web genre pages (`/genres`, `/genres/{slug}`; old name URLs redirect) and the API (`GET /api/library/genres`, `/genres/{slug}`, `genres` in artist and album detail) read the tables.
- `php artisan library:sync-genres` rebuilds them from the stored metadata (the migration runs it once); run it again after changing `GenreNormalizer` rules (bump `GenreNormalizer::VERSION`).

## Where it shows in the web UI

- **Artist page** (`/artists/{id}`): artist photo (TheAudioDB, else the top album cover), bio, genres, mood/style/tag chips, area/country, type and years, listeners and plays with the service they come from, links (`Artist::details()`).
- **Album page** (`/albums/{id}`): a line of release type · format · year · label · catalog number · track count, genres (the artist's when the album has none), mood/theme/tag chips, rating and listeners, the summary, and a Credits card from Discogs (`Album::details()`).
- **Track rows on the album page:** the real track number when a DLNA server sent one, an *E* badge for explicit tracks, and an info button that opens genres, file quality (`Track::audioQuality()`), credits by role (`Track::credits()`), Spotify popularity, listeners and plays, ISRC and a MusicBrainz link. `Track::DISPLAY_METADATA` lists the keys the album controller loads.
- **Library page** (`/library`, follows the scope switch; `App\Domain\Library\LibraryOverview`, cached 10 min per scope): *Browse by Genre* (the genres most artists have, tinted by `GenreColors`), *Recently Added* with enriched album cards, *Discover* (artists similar to the ones you play most, albums by mood and by tempo from the audio analysis, highest rated albums from TheAudioDB) and *Library at a Glance* (totals, albums per decade, how complete the enrichment is: covers, artist genres, release details, analysed own files). A section without data is left out.
- **Albums list** (`/albums`): the same enriched cards (`<x-album-card detail>`: release type · year · label, two genres, average BPM/loudness of analysed own files via `AlbumSound`, rating, listeners), filters for genre, mood and tempo (only those that exist), and sorts by rating and ListenBrainz listeners.
- **Album page:** a *Sound* card (average tempo, loudness, danceability, common keys, moods, linking to the mood filter) for albums with analysed tracks.
- **Genre pages** (`/genres`, `/genres/{slug}`).
