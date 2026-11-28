# Library export (the source side of an import between ReMoment servers)

Part B of [../architecture/import-and-dlna-server.md](../architecture/import-and-dlna-server.md) (v2.0 workstream 2). This is the **source** side only: another ReMoment server reads the local library and what this server already computed, so it need not re-analyse. The importing side (peers, pairing by approval handshake, `AcquireFile` for `kind=remoment`, applying the data) is **not built yet**. Admin token only; Standard and Full profiles. Unverified between two real servers.

`GET /api/info` has `server_id` (a UUID kept in the settings): the same server is recognised after an address change and an importer refuses to import from itself.

| Route | Answer |
|---|---|
| `GET /api/admin/library-export/manifest` | `{ format, server_id, counts: { tracks }, models: { embedding: [{ model, dimensions }], analysis_stages: { stage: { version: true } } } }` |
| `GET /api/admin/library-export/tracks?cursor=&limit=200&embeddings=1` | `{ data: [record], next_cursor }`, in track id order (limit 1-500); `next_cursor` null at the end |
| `GET /api/admin/library-export/tracks/{trackId}` | `{ data: record }`; 404 without a present original file |

The file itself is fetched from the open `/stream/{id}.{ext}` (the record's `file.stream` is relative; join it to the address used for the API).

## Record (`format: 1`)

```
id, format
identity:        title, artist, album_artist, album, track_number, disc_number, year, released_at, duration, mbid, isrc, acoustid_id, acoustid_recording_mbid
file:            sha256, size, extension, mime, codec, bitrate, sample_rate, bit_depth, channels, stream
metadata:        [{ key, value, type, source }]  knowledge rows of the track (genres, tags, lyrics ...)
album_metadata, artist_metadata: the same for the album and the artist (bios, similar ...)
analysis:        the result columns of file_analyses (FileAnalysis::RESULTS) + stages (versions), content_hash, analyzed_at; null when not analysed
embedding:       { model, dimensions, content_hash, vector (base64 of little-endian float32) }; null without one or with embeddings=0
```

Only **local tracks** (a present original file) are exported. Never: Spotify ids or URLs, DLNA stream URLs (`dlna_url`, `external_id` rows and any `files`, `dlna*` or `spotify*` metadata source), stem audio, proxies. Derived data (analysis, embedding) belongs to the audio: the importer applies it only when the downloaded file's sha256 equals `file.sha256` and the stage and model versions match its own (see the plan, B.3).
