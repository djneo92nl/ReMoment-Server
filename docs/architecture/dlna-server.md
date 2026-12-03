# ReMoment as a DLNA MediaServer

Part C of [import-and-dlna-server.md](import-and-dlna-server.md) (v2.0 workstream 3). Any DLNA client (TV, hi-fi streamer, VLC, BubbleUPnP, foobar2000) can browse and play the **local files** of the library without the app. Standard and Full profiles. **Unverified on real devices**: only tested against its own XML (feature tests) so far.

## What is built (steps C1, C2 and the Search part of C3)

| Piece | Where |
|---|---|
| Settings: on/off (`dlna_server_enabled`, **off by default**), name (`dlna_server_name`, default "ReMoment"), stable UDN (`dlna_server_udn`, generated once), SystemUpdateID | `App\Domain\DlnaServer\DlnaServerSettings`; form on `/settings/dlna` |
| Device description `GET /upnp/description.xml`, SCPDs `/upnp/ContentDirectory.xml`, `/upnp/ConnectionManager.xml` | `Descriptions`, `DlnaServerController` |
| SOAP control `POST /upnp/ContentDirectory/control` (`Browse` with BrowseMetadata and BrowseDirectChildren, paging, `GetSearchCapabilities`, `GetSortCapabilities`, `GetSystemUpdateID`) and `POST /upnp/ConnectionManager/control` (`GetProtocolInfo`, `GetCurrentConnectionIDs`, `GetCurrentConnectionInfo`); faults 401, 402, 701, 710 | `Soap`, `DlnaServerController` |
| Object tree: `0` root, `ar` Artists, `al` Albums, `tk` Tracks (all local tracks by title, honours `SortCriteria`), `ge` Genres, `pl` Playlists, `rc` Recently added (newest 100), `rd` Rediscover (the album shelves of `Rediscover`, `rd:{section}`, only those with local albums), `ra` Random albums (30, new at every browse); `ar:{id}`, `al:{id}`, `ge:{id}`, `pl:{id}`, tracks `tr:{id}` | `ContentTree` |
| DIDL-Lite for containers and music tracks (title, creator, album, track number, genre, date, `albumArtURI` from the artwork proxy, `res` with `protocolInfo` `DLNA.ORG_OP=01`, size, duration, bitrate, sample rate, channels) | `DidlWriter` |
| `Search` (`SearchCriteria` parser: `and`, `or`, parentheses, `=`, `!=`, `contains`, `doesNotContain`, `derivedfrom`, `exists`; properties `dc:title`, `dc:creator`, `upnp:artist`, `upnp:album`, `upnp:genre`, `upnp:class`; asks for tracks, albums or artists by class; scoped to `0`, `ar:{id}` or `al:{id}`; `SortCriteria` on `dc:title`, `upnp:artist`, `upnp:album`, `dc:date`; faults 708, 709, 710); SystemUpdateID follows `LibraryCache`'s last library write | `SearchCriteria`, `SortCriteria`, `ContentTree::search` |
| SSDP announcer: answers M-SEARCH for `ssdp:all`, `upnp:rootdevice`, the UDN, the MediaServer device and both services; `NOTIFY alive` at start and every half of `max-age` (1800 s), `byebye` on exit, replies spread over the MX window | `dlna:serve` (`App\Console\Commands\DlnaServe`), `App\Integrations\Upnp\Server\SsdpPackets` |

Rules: only **present, non-hidden files of our own** are listed (no Spotify, no DLNA relay, no inbox); the files are streamed by `/stream/{id}.{ext}` (Range, DLNA headers); the URLs use `STREAM_BASE_URL` rules (`StreamUrl`); covers are our processed proxy (never an original URL) and absent until processed. A request from a **public address** is answered `403`; while the setting is off every `/upnp/*` is `404`. Profile gate: `upnp/*` is a `library` route, the `dlna-server` supervisor program (`START_DLNA_SERVER`) runs in Standard and Full.

## Running the announcer

`php artisan dlna:serve` runs under supervisor (program `dlna-server`) and idles while the setting is off; `--once` announces once and exits (a check). It binds UDP 1900 and joins 239.255.255.250: **multicast does not cross a Docker bridge**, so the container needs host networking (the same constraint as the device listeners), and Docker Desktop for Mac cannot do it: develop with the app on the host (`composer dev`). Without it a client still works when given the description URL (shown on `/settings/dlna`). The announced `LOCATION` uses `STREAM_BASE_URL`'s host when set, else the address of the interface that talks to the client.

## Sorting and settings API

`Browse` honours `SortCriteria` (`dc:title`, `upnp:artist`, `upnp:album`, `dc:date`) on Artists, Albums and a genre's tracks; the other containers keep their order. An unsupported property answers 709. Apps read and change on/off and the name with `GET`/`PUT /api/admin/dlna-server` (admin token) or the MCP tool `dlna_server`.

## The call log and what the Moment does (read 2026-12-03)

Every ContentDirectory call is one line in `storage/logs/dlna-*.log` (client, user agent, arguments incl. `Filter`, status, `returned`/`total`, `ms`; `DLNA_LOG=false` switches it off). On production the files are in `/opt/remoment/storage/logs/` on the host. Read from the first two days (206 lines):

- **Callers.** The BeoSound Moment speaker (192.168.1.84) and a second B&O device (.93) both identify as `Twonky-NMC/8.4.1`; they run the same sequence in lock step. Others: `dLeyna/0.6.0 GUPnP` (a Linux client; its `GetSortExtensionCapabilities` and `GetFeatureList` get a correct `401` fault), a `Linux2.6` UPnP stack (capabilities only) and a `BangOluf…` tablet app (only `Browse` of `0`, `ar` and one artist).
- **Order.** `GetSystemUpdateID`, `GetSearchCapabilities`, `GetSortCapabilities`, then `Browse 0` (8 children) and, for every container it shows, a `BrowseMetadata` of the container and of its parent followed by `BrowseDirectChildren StartingIndex=0 RequestedCount=50 SortCriteria=""`. It reads the root shelves `ar`, `al`, `tk`, `ge`, `pl`, `rc`, `rd` one by one and descends into single artists and albums. This is how the tablet's browsing works.
- **Playlists.** It does reach `pl` (`BrowseDirectChildren` answers 2) and then asks `Search ContainerID=0 SearchCriteria='upnp:class derivedfrom "object.container.playlistContainer"'`. **We answered 0**: `search()` knew only tracks, albums and artists, so a playlist class fell through to the track kind. And every container was written with the class `object.container` (`container()` merged its extras with `+`, which keeps the left value), so an artist, album and playlist were indistinguishable from a folder. Both fixed; a test uses the speaker's exact criteria.
- **Never seen:** a page past `StartingIndex=0` (so only the first 50 of 604 artists, 786 albums and 3675 tracks were requested), a `Search` other than the playlist one, and a browse of a playlist's tracks. No errors, no call stops early. The old log had no timing; `ms` is new.
- **A harvest (2026-12-03 19:21–19:29 UTC, started by `action: harvest` on the ReMoment entry of `BeoDevice/dlnaSettings`, 3.5 min).** It walks `0`, then the shelves `ar`, `al`, `ge`, `pl`, `rc`, `rd`, `ra`, and **pages the flat `tk` folder** (`StartingIndex` 0, 50, 100 … 3650, 74 pages, `Filter=*`, no `SortCriteria`) which is where its tracks come from. It browses each playlist (`pl:{id}`, 50 and 20 items) and then does the same `BrowseMetadata` of the container and its parent around every folder. It reads `ar`, `al` and `ge` only once, page 0 of 604 / 786 / 174, and never goes into a genre. No `Search`, no errors, all 200. The other speaker (.84) made 123 calls in the same minutes by itself (probably because the update ID changed with the deploy).
- **Slow.** `ms` averaged 556 and peaked at 4.5 s for a 50-track page (`tk`, `rc`), 2.4 s for `ar`. Cause: `trackObject()` read files, genres and metadata with 3-4 queries per track (85 queries for a 20-track page). Tracks are now eager-loaded (17 queries whatever the page size; a test fails if it grows per track). Artist and album pages still count children per row.
- **After the fix the speaker holds the 2 playlists** (`playList` total 2, 20 and 50 items) but still **no genres (0), and empty genre, year and mood on its tracks** although our DIDL has `upnp:genre` and `dc:date` on every track. Our genre folders were plain `object.container` and the speaker never entered one: they are now `object.container.genre.musicGenre` (a guess at what it recognises; **unverified until the next harvest**). Year and mood: a Jellyfin server harvested the same way gives the same empty genre, year and mood (506 tracks checked), so they are not something our DIDL lacks; see `ase-moment-features.md`, "DLNA settings on the speaker".
- **Not answered yet:** the MP3 second `res` cannot be judged from the log (nothing in it shows the `res` list; check on the speaker whether it plays), and whether the speaker's own library (`BeoContent/music/dlnaProfile`) fills from this walk is a speaker-side question (phase 5 of `ase-moment-features.md`).

## Lossy second `res`

A client whose User-Agent or `X-AV-Client-Info` contains an entry of `no_flac_clients` (`config/dlna_server.php`, env `DLNA_SERVER_NO_FLAC_CLIENTS`) gets, next to the original, a second `<res>` with the `mp3-mid` proxy (`audio/mpeg`, `DLNA.ORG_CI=1`), when proxies are enabled and the file is not already MP3/AAC. The default list is a guess and unverified on hardware.

## Not built yet (C3 and C4)

eventing (never planned), the optional live-Spotify entry (decided against, 2026-11-28), the hardware pass (B&O, Sonos, TVs, WiiM, foobar2000, VLC, BubbleUPnP).
