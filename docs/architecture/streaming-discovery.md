# Streaming as discovery: playable wishlist and new artists

Status: **built (2026-12-24)**, tested with fakes; playback on real speakers is **unverified**. Two features that let a streaming service help the library grow:

1. **Playable wishlist**: listen to a wished song before buying or ripping it.
2. **"Artists you don't have yet"**: a Discover shelf of artists close to what you play, with no album in the library.

The shelf brings in new music, the wishlist gives it somewhere to go: *see an artist → listen → want → buy or rip → the wish closes by itself*.

## What does not change

- The library is the local tracks. Nothing from Spotify is imported, and a streaming track cannot be a favorite.
- A wish means "buy or rip". It closes only when the song is owned (own file or DLNA), never because it can be streamed.
- ListenBrainz says **what** to suggest, Spotify only **plays** it. Spotify's own recommendation endpoints are not used ([spotify-api-audit.md](spotify-api-audit.md)).
- Both features sit behind the existing `catalogue` profile gate (Standard and Full) and stay closed to client tokens.

## Where we were

| Before | Gap |
|---|---|
| `wanted_tracks` keeps artist, title, album, cover | No service id, so a wished song has no play button. The star on a Spotify track knows the id and drops it (`WantsStreamingTracks`) |
| Wished **albums** can already "Play on Spotify" | Only songs need work |
| `similar_artists` was stored from Last.fm `artist.getinfo` (now ListenBrainz: metadata-enrichment.md) | Names only: a handful per artist, no score. Names not in the library are filtered out wherever they are shown |
| `/external/spotify/artists/{id}` shows any artist, with play and want | Nothing leads there except search |

## 1. Playable wishlist

**Data.** Two nullable columns on `wanted_tracks`: `spotify_uri` and `spotify_checked_at` (looked up, also when nothing was found).

**Getting the id**
- Wanted from a Spotify page: store the id that is already there. No lookup.
- Wanted from history, radio or by hand, and all existing wishes: a queued job searches Spotify once by artist and title. It stores a match only when both normalized names are equal. No match is retried after 30 days.
- The job uses the `spotify` rate limiter and does nothing while Spotify is not connected.

**Playing**
- One song: if the library has a copy the device can play, play that; otherwise the Spotify URI.
- **Play all** (and shuffle): the wished songs with a Spotify id, newest first, at most 100 (`MAX_SPOTIFY_URIS`). It is Spotify only, because a queue cannot mix local files and Spotify. Songs without an id are skipped and counted: "Playing 18 of 21 songs".
- Wished albums are not part of Play all; they keep their own button.

**Web.** On `/library/wishlist`: a play button per song, Play all and Shuffle above the list, and "Not found on Spotify" in place of the button when the lookup found nothing.

**API and MCP**
- `WantedSong` gains `spotify_uri` (nullable).
- `POST /api/library/wanted-tracks` accepts an optional `spotify_uri`.
- `POST /api/devices/{id}/library/play-wishlist` `{ shuffle?, song_id? }` → `{ status, queued, skipped }`; `422 not_playable` when nothing can play.
- MCP: `play_from_library` type `wishlist`.

## 2. "Artists you don't have yet"

**Source.** ListenBrainz' similar artists (labs API, no key; `ListenBrainzClient::similarArtists`): artists people play in the same session, up to 100 with a score, asked by MusicBrainz id. The score is a count, so each answer is scaled to its own highest (match 0 to 1). A nightly job reads it for your most-played artists only; one without a MusicBrainz id is skipped. The plan was Last.fm `artist.getsimilar`, but on 2026-12-25 Last.fm answered `403`, error 33 "Pro Required", to `artist.getsimilar` and `artist.getinfo` with the owner's key.

**Picking**
1. Seeds: the 40 artists played on the most different days in the last 180 days, topped up with favorite artists when there is little history.
2. For each candidate, add up over the seeds: match score × seed weight (seed weight = log of its play days, so one obsession does not fill the shelf).
3. Drop the seeds themselves, dismissed artists, and artists the household has music of: an own file, a DLNA track or a disc on the shelf. An artist record that exists only because of streaming or radio does not count, so it stays in.
4. Keep the top 60. The shelf shows 18 of them, shuffled by date like the other daily shelves.

**Reason**: the two strongest seeds, e.g. "Similar to Radiohead and Feist".

**Data.** One table, `suggested_artists`: `name`, `name_key` (unique), `mbid`, `score`, `seeds` (JSON), `spotify_id`, `image_url`, `spotify_checked_at`, `dismissed_at`, timestamps. The nightly job replaces the scores and keeps dismissed rows. The Spotify id and photo are looked up once per artist, by exact normalized name.

**Cost.** At most 40 ListenBrainz calls per night, one a second (an answer is kept 14 days, a refusal never; when all are refused the shelf stays as it is), and up to 60 Spotify searches the first night, then only for new names. Nothing is called while a page loads.

**Web.** A shelf in the Discover hub, after the daily mix. A card opens the existing Spotify artist page, plays the artist, or dismisses it ("Not interested"). Without a Spotify match the card links to Last.fm and has no play button.

**API and MCP**
- A `suggested_artists` section in `GET /api/library/discover` with a **new kind, `external_artist`**. The existing `artist` kind promises a library id that these artists do not have. Checked in the client code: the handheld client skips an unknown kind, the Moment app shows a tile that says the artist is not in the library yet.
- `PUT /api/library/suggested-artists/{id}/dismissed` `{ dismissed: bool }`, as the catalogue does for "not interested".
- MCP: `browse_library` kind `discover` has it automatically; dismissing is the `catalogue` action `dismiss_artist`.

**Left out when** there is nothing to suggest, like every other empty section.

## As built

- Wishlist: `Domain\Catalogue\WantedTrackSpotify` (lookup), `WishlistPlayback` (play), job `LookupWantedTrack`, `catalogue:wanted-tracks` (nightly 03:10, also the backfill).
- Artists: `Domain\Catalogue\SuggestedArtists` (seeds, scoring, shelf), jobs `RefreshSuggestedArtists` and `LookupSuggestedArtist`, `catalogue:suggest-artists` (nightly 03:20), numbers in `config/discover.php` `suggested_artists`.

## Build order

| Step | What | Size |
|---|---|---|
| 1 | Wishlist: columns, store the id on want, lookup job, backfill of existing wishes | S |
| 2 | Wishlist: play, play all, web, API, OpenAPI, MCP, docs | S |
| 3 | Artists: table, nightly job, scoring, profile gate | M |
| 4 | Artists: Discover section, web card, dismiss, OpenAPI, MCP, docs | S to M |

Steps 1 and 2 are useful alone. Tests fake Spotify (`FakesSpotify`) and Last.fm; the scoring gets its own unit test. Playback on real speakers has to be checked by hand.

## Risks

- **Wrong match**: two artists can share a name. An exact name match does not prevent that, so the card shows the photo and can be dismissed.
- **Suggestions too obvious**: the data leans towards popular artists. If that shows, lower the score of artists with very many listeners.
- **Owners** ([multi-user.md](multi-user.md)): wishes are to become personal. Dismissals and seeds should follow then; this design is household-wide, like the wishlist today.

## Decisions (2026-12-24)

1. **When**: now, before the 1.0 schema squash (owner). The squash has to take in the two new `wanted_tracks` columns and the `suggested_artists` table.
2. **An artist cannot be wanted**: you want songs and albums; a suggested artist is something to open or dismiss (as proposed).
3. **The shelf shows without Spotify too**, with Last.fm links (as proposed).

## Later, not in this plan

- "You keep streaming this": suggest wishes from what you often stream but do not own.
- "Complete the album or artist" on the Discover hub.
- A Spotify-only discovery mix, built from the suggested artists.
