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

## Lossy second `res`

A client whose User-Agent or `X-AV-Client-Info` contains an entry of `no_flac_clients` (`config/dlna_server.php`, env `DLNA_SERVER_NO_FLAC_CLIENTS`) gets, next to the original, a second `<res>` with the `mp3-mid` proxy (`audio/mpeg`, `DLNA.ORG_CI=1`), when proxies are enabled and the file is not already MP3/AAC. The default list is a guess and unverified on hardware.

## Not built yet (C3 and C4)

eventing (never planned), the optional live-Spotify entry (decided against, 2026-11-28), the hardware pass (B&O, Sonos, TVs, WiiM, foobar2000, VLC, BubbleUPnP).
