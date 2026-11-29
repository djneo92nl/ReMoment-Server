# Library owners ("profiles")

Phase 1 of [../architecture/multi-user.md](../architecture/multi-user.md) (v2.0 workstream 4). An **owner** says whose library, playlists and history these are. Decided 2026-11-28: it is **not an account** (no registration route, no roles, no password), it **never grants admin rights** (the admin gate stays the one shared login, [admin-auth.md](admin-auth.md)), and in code the word is *owner* (`LibraryOwner`), because "profile" already means the install profile control/standard/full. In the UI it is called a profile. Standard and Full only; Control has no library and answers `422 not_available_in_profile`.

**Phases 1 and 2 are built: the identity and who-owns-which-track. Nothing is filtered yet.** Every library, playlist, favorite and history row is still shared by everyone; what an owner *sees* (phase 4) and the per-owner data (phase 3) are in the plan. A guest (no owner) sees everything local, as today.

## Choosing who you are

| Client | How |
|---|---|
| Web | The chooser at `/owners` (navigation entry showing the current name, or "Guest"): "Use this profile", with the PIN when the profile has one. The choice is the encrypted cookie `remoment_owner` (one year). "Continue as a guest" clears it. |
| API, ESP32, apps | `X-Owner: {slug}` for an owner **without a PIN**. A PIN-protected owner cannot be claimed by a header: `POST /api/owners/{slug}/login { pin, device_name }` returns `{ token: "rmo_…", owner }` once; send `Authorization: Bearer rmo_…`. |
| No choice | A guest. |

The `owner` middleware (web and api groups) resolves this and never rejects; `owner.required` (for what will write to a library, playlist or favorite) answers `401 owner_required` (the web: a redirect to the chooser). Owner tokens (`rmo_`) are not admin tokens (`rmt_`): they open no admin route. The PIN is 4 to 8 digits, stored hashed, five wrong tries per address and owner lock it for five minutes (`429`); it keeps a child from acting as a parent, not a determined person. A new, changed or removed PIN signs every app out of that owner.

## Routes

| Route | Who | |
|---|---|---|
| `GET /api/owners` | open | `{ data: [{ id, name, slug, color, protected, house, exposed }] }`, the House owner last |
| `GET /api/owner` | open | who this request is: `{ data: Owner \| null }` |
| `POST /api/owners/{slug}/login` | open, rate limited | PIN to token; `401 invalid_pin`, `404`, `429 too_many_attempts` |
| `POST /api/admin/owners` | admin | `{ name, pin?, color? }`; `422 invalid` (empty or taken name, bad PIN) |
| `PUT /api/admin/owners/{id}` | admin | `{ name?, pin?, clear_pin?, color?, exposed? }`; the slug never changes |
| `DELETE /api/admin/owners/{id}` | admin | `422` for the House owner |

Names are unique ignoring case. Settings > Profiles (`/settings/owners`, admin login) does the same in the browser. MCP: tool `owners` (`list` open, the rest admin).

**House:** the shared owner of what nobody owns (decided 2026-11-28), made on first use (`Owners::house()`); a deleted profile's library will go to it once ownership exists (phase 2). `exposed` (visible to other servers) is stored but nothing reads it yet.

## Ownership (phase 2)

`library_ownerships` links an owner to a **track** (not a file): the same recording in another encoding is another file but one track, and a duplicate upload (same sha256) only adds a link, never a second copy.

| Route | |
|---|---|
| `GET /api/library/tracks/{id}/owners` | open: who has the track in their library |
| `POST /api/library/tracks/{id}/ownership` | an owner (`X-Owner` or token; a guest gets `401 owner_required`): add to my library, `201` or `200` when it was there |
| `DELETE /api/library/tracks/{id}/ownership` | an owner: remove from my library, `{ deleted }`; `404 not_in_library` |

- **Removing** drops only the link. The track and its files are deleted when no owner is left (the existing `deleteTrack` rule); a track nobody ever owned (from before profiles) is never deleted by this.
- **Upload:** the browser upload on `/settings/storage` puts the track in the library of the owner chosen in that browser (`ProcessLibraryUpload`, `LibraryFiles::upload($name, $stream, $owner)`); the upload row says `duplicate` when the bytes were already there. `library:import-dlna --owner=Anna` and `library:import-peer --owner=Anna` put what they import in that profile's library (a duplicate only gains the link); without `--owner` nobody owns it. **Scans** put new files in the library of the location's owner (`library_owner_id` on a storage location, set through `PUT /api/admin/storage/locations/{id}`), else House; only once at least one profile exists, so an install without profiles keeps its tracks unowned and shows no House.
- **The first profile inherits the existing library:** `php artisan owners:adopt "Anna"` (makes the profile when needed) gives it every local track nobody owns; `--undo` takes them out again (links only).
- **Deleting a profile** hands its tracks to House (decision 2026-11-28); House cannot be deleted. `storage_locations.library_owner_id` is whose a scan of that location is.
- MCP: `owners` actions `track_owners`, `add_to_library`, `remove_from_library`; the acting owner is the connection's `X-Owner` header (the bridge forwards it).
