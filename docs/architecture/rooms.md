# Rooms

Status: **built (2026-11-25), not verified on real hardware** (the volume and pause fan-out use the same driver calls as the per-device endpoints, which are).

A room is a named place in the house that devices belong to. It exists so that clients and automations can say "the kitchen" instead of a list of device ids, and so that a place can have its own volume ceiling.

## Decisions

- **One room per device** (`devices.room_id`, nullable, `ON DELETE SET NULL`). Rooms are not groups: multiroom presets and sync groups stay the way to play together, and a device in a room can be in any of those. (B&O calls a multiroom member a "room" too; in this app "room" means the place, and the multiroom UI says "session".)
- **Not an account feature.** Rooms describe the house, not a person. Open like multiroom presets: no admin token, no profile. This keeps the one-shared-admin rule of CLAUDE.md intact.
- **The volume maximum reuses `VolumeLimits`**: `capFor()` takes the lowest of the device max, the device's quiet-hours max and the room max. Every existing enforcement path (API set, `DeviceVolume`, the listener correction, the one-minute `enforceDue`) therefore honours it without change. `enforceDue` also scans devices whose room has a maximum.
- **Control profile too.** Rooms are device control, so they are not gated by `Profile::allows('library')`.
- `Rooms::assign()` replaces membership in two updates, so moving a device between rooms needs no extra step.

## Built

| Piece | Where |
|---|---|
| Tables | `rooms`, `devices.room_id` (migration `2026_11_25_110000`) |
| Domain | `App\Domain\Rooms\Rooms` (CRUD, assign, `setVolume`, `pause`, `toArray`) |
| REST | `RoomController`, [rooms.md](../api/rooms.md), `openapi.yaml` (tag Rooms, schemas Room, RoomInput, RoomAction, `room` on DeviceList) |
| Web | `/rooms` (`Livewire\RoomManager`), nav entry "Rooms" |
| MCP | tool `rooms`; `list_devices` / `get_device` show `room` |
| Tests | `tests/Feature/Api/RoomApiTest.php`, `test_rooms` in `AdminAreasMcpTest` |

## Not built yet (candidates)

- **Start volume per room** (applied when something starts playing there): needs a playback hook, so not in the first version.
- **Room profiles** (night mode, quiet hours per room): the per-device quiet hours exist; a room-level set would write them for all members. Scenes cover the rest today.
- **Room as a scene or MQTT/Home Assistant target**, and the room name on the device cards and in the device picker (grouping by room).
- **Clients pinned to a room** ("this tablet is the kitchen"): a client setting, not a server one.
- **Default station or source per room.**
