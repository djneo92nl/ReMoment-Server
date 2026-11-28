# Library owners ("profiles")

Phase 1 of [../architecture/multi-user.md](../architecture/multi-user.md) (v2.0 workstream 4). An **owner** says whose library, playlists and history these are. Decided 2026-11-28: it is **not an account** (no registration route, no roles, no password), it **never grants admin rights** (the admin gate stays the one shared login, [admin-auth.md](admin-auth.md)), and in code the word is *owner* (`LibraryOwner`), because "profile" already means the install profile control/standard/full. In the UI it is called a profile. Standard and Full only; Control has no library and answers `422 not_available_in_profile`.

**Phase 1 builds only the identity: nothing is filtered yet.** Every library, playlist, favorite and history row is still shared by everyone; ownership, per-owner data and the remaining phases are in the plan. A guest (no owner) sees everything local, as today.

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
