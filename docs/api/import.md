# Library import (from a DLNA server, from another ReMoment server)

Copies the tracks of a DLNA server into the local library (own files): the file, its tags and cover, indexed and laid out like any upload. Admin token only (`Route::middleware('admin.token')`), Standard and Full profiles (`file_storage`; Control answers `422 not_available_in_profile`). Design and the later parts (another ReMoment server, ReMoment as DLNA server): [../architecture/import-and-dlna-server.md](../architecture/import-and-dlna-server.md). MCP tool: `import_library`. Artisan: `library:import-dlna`.

Decisions (2026-11-28): the DLNA source **stays linked** after the import (setting `import_unlink_source` drops it, "move"); a track the server **only offers as its own transcode is accepted** (setting `import_allow_transcodes`, env `IMPORT_ALLOW_TRANSCODES`, default on); play history, favorites and wants are not part of a DLNA import.

## Flow

1. `POST /api/admin/import/dlna/plan` — pre-flight, moves nothing.
2. `POST /api/admin/import/dlna` — same body; writes the plan into `import_items` and queues one `AcquireFile` job per track on the `heavy` queue (`202`). Refuses (`422 cannot_import`) when the planned bytes plus `IMPORT_MIN_FREE_MB` (1024) do not fit on the library location, or when there is no library location.
3. `GET /api/admin/import/batches/{batch}` — counts per status and the items. `GET /api/admin/import/batches` — the newest 50 batches.
4. `DELETE /api/admin/import/batches/{batch}` — cancels what is still `queued`; a running download finishes.

Body of plan and start: `server_id` (required, a known DLNA server), `root` (a folder to start in: title, object id or a path like `Muziek/Albums`; unknown folder → `422 unknown_folder`), `album` (only tracks whose album name contains the text), `limit`, `allow_transcodes` (overrides the setting).

## Plan

```json
{ "data": { "server": "NAS", "total": 120, "importable": 112, "bytes": 3817865216, "free_bytes": 91234234368,
  "min_free_bytes": 1073741824, "enough_space": true, "skipped": { "already_local": 6, "no_resource": 2 },
  "skips": [{ "title": "…", "reason": "already_local" }], "sample": [{ "title": "…", "filename": "Coldplay - 05 Yellow.flac", "bytes": 47500000, "transcoded": false }] } }
```

`free_bytes` is `null` for an S3 location (never blocks). Skip reasons: `no_resource` (no `res` at all), `transcode_only` (only when transcodes are switched off), `not_audio`, `already_local` (the scan's track already plays from a file of ours), `over_limit`.

## Which `res` is imported

A DIDL item can carry several `res`: the original and the server's own transcodes (`DLNA.ORG_CI=1` in the fourth `protocolInfo` field). The original wins; among originals the largest `size`, then the highest `bitrate`, then a lossless MIME over a lossy one (`DlnaResourcePicker`). When only transcodes remain the best of them is used and the plan marks it `transcoded`. Downloads send `getcontentFeatures.dlna.org: 1` and `transferMode.dlna.org: Streaming`; a server without `Range` support still works (a failed file starts over).

## The job and the report

`AcquireFile` pipes the HTTP body into `LibraryFiles::stageUpload` (no temp file), writes the DIDL tags into a file that has **no tags at all** (`ImportTagFallback`, ffmpeg copy, never a file that already has tags), then indexes and places it (`indexStaged`, `placeInLibrary`). The track merges with the one the scan made (`LibraryIdentity`) and plays from the file; enrichment and analysis are queued as for an upload. Bytes the library already holds are not stored twice. At most `IMPORT_CONCURRENCY` (2) downloads per server run at once.

`import_items` (one row per source track, unique on kind + server + DLNA object id) is the report and the resume point: `status` `queued`, `running`, `done`, `skipped`, `failed`, `cancelled`, plus `reason` (`already_local`, `transcode_only`, `no_resource`, `http_404`, `not_audio`, `unreadable`, `error`, `cancelled`), `track_id`, `bytes`. Starting again skips items that are `queued`, `running` or `done` and retries the others. A 4xx from the server fails the item (no retry); a connection error or 5xx is retried with backoff (30 s, 2 min, 10 min), then the item is `failed`.

## Web UI

`/settings/dlna` (admin login): each server has **Import to local library** (Livewire `DlnaImport`): optional folder and album filter, "Check what would be imported" (the plan: tracks, size, free space, skips), "Start import", then a live count (imported, waiting, failed, skipped) and "Cancel what is still waiting". Same code as the REST API. Hidden in profiles without `file_storage`.

## Import from another ReMoment server

Part B of the plan: the command line, REST (`GET|POST /api/admin/peers`, `POST /api/admin/peers/{id}/refresh|plan|import`, `DELETE /api/admin/peers/{id}`; same body `artist`, `album`, `limit`, `all`, `owner_id`) and the MCP actions `peers`, `add_peer`, `refresh_peer`, `plan_peer`, `import_peer`, `remove_peer` of `import_library`. The web page is **Settings > Other ReMoment servers** (`/settings/peers`, admin login): add by address, Check for the approval, Forget, and per connected server an import panel (artist and album filter, the profile that gets the tracks, plan, start, live counts, cancel). Follow a batch with `GET /api/admin/import/batches/{batch}`. Pair once with the **approval handshake** ([peer-requests.md](peer-requests.md)), then import; the source side is [library-export.md](library-export.md).

```
php artisan peer:add http://192.168.1.20:8080 --wait=120     # the other admin approves under Settings > Admin & Apps
php artisan library:import-peer --dry-run                    # the plan: tracks there, to download, already here, skips, bytes, free space
php artisan library:import-peer --yes [--artist= --album= --limit= --all]
```

`peers` holds the other server (url, `server_id`, the token encrypted, `last_cursor`). The plan reads the source's export records page by page from the cursor; a full run (no `--artist`, `--album`, `--limit`) moves the cursor, so the next run asks only for what is new (`--all` looks at everything again). One `import_items` row per remote track (`kind=remoment`, the remote track id as key); the same `AcquireFile` job streams `/stream/{id}.{ext}` into the library.

What is applied (`ApplyRemoteRecord`), after the record is fetched again with its embedding:
- **A file this library already holds** (same sha256) is not downloaded, only mapped and filled in.
- **Knowledge** (genres, lyrics, bios, MBIDs of the track, album and artist) fills **blanks only**, source `remoment:{server_id}`; an existing value is never overwritten.
- **Analysis and embedding** only when the stored file's sha256 equals the record's, so they belong to the same audio. A mismatch keeps the file, applies no analysis (item `done`, reason `hash_mismatch`), and the normal local analysis runs. A local analysis is never replaced. The source's stage versions are recorded as they are (decision 2026-11-28: apply when the model matches); a stage whose version differs from this server's is recomputed by the normal backlog. An embedding of another model (`Embeddings::MODEL`) or size is skipped: one model per table.
- Not imported by default (and not yet at all): playlists, favorites, wants, play history.

Unverified between two real servers; tested with a faked source built from the real record format.

## Not built yet

"Copy to local library" on album and artist pages, playlists and the optional favorites, wants and history, a nightly keep-in-sync, the `import.failed` alert, progress in `StorageTasks`, and the `res` list stored by the scanner (`dlna_res`): the importer browses the server itself. Everything is unverified on real hardware (MiniDLNA, Synology Media Server).
