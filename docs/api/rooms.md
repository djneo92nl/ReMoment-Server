# Rooms (`/api/rooms`)

Named places in the house; **a device is in at most one room**. A room carries a name, an icon key (the client picks the glyph), an order and an optional **maximum volume** that caps every device in it. **Open like multiroom presets, no admin token** (a room is a household setting, not an account; same as the `/rooms` web page). One implementation, `App\Domain\Rooms\Rooms`. MCP: tool `rooms`. Design and decisions: [../architecture/rooms.md](../architecture/rooms.md).

```
GET    /api/rooms                  → { data: [Room] }
POST   /api/rooms                  { name, icon?, max_volume?, device_ids? }              → 201 { data: Room }
GET    /api/rooms/{id}             → { data: Room }
PUT    /api/rooms/{id}             { name?, icon?, max_volume?, sort_order?, device_ids? } → { data: Room }
DELETE /api/rooms/{id}             → { status: "ok" }          (its devices stay, without a room)
PUT    /api/rooms/{id}/volume      { volume }                  → { status, volume, set, failed }
POST   /api/rooms/{id}/pause       → { status, paused, failed }
```

`Room` is `{ id, name, icon, sort_order, max_volume, device_ids, devices: [{ id, name }] }`.

- `name` is required on create (max 100, trimmed). `icon` is a lowercase key (`a-z`, `0-9`, `-`, max 40) or null. `max_volume` is 0–100 or null (send `null` to remove it). `sort_order` is the position in lists; new rooms go last.
- `device_ids` **replaces** the room's devices: the listed devices join, the others leave, and a device that was in another room moves. Unknown or duplicate ids are `422`.
- **Volume maximum.** `VolumeLimits::capFor()` takes the lower of the device's own limit (and quiet-hours limit) and its room's `max_volume`, so the device's `volume_limit` in the device list already includes it, and the one-minute enforcement lowers a device that is above its room's maximum, like any limit.
- **volume** sets every device of the room that has volume control, each held to its limit; `set` lists the level each got. **pause** pauses every device through its media controls (routed like the per-device pause). Both answer `200` with `status` `ok`, or `partial` when some devices failed (listed in `failed` with a message); `502 driver_error` when nothing worked. A device without the control is skipped, not a failure.
- Devices answer with `room: { id, name }` (null when roomless) in `GET /api/devices` and `GET /api/devices/{id}`.
- Any guest-level operation is scene-capable (`SceneOperations`), so a scene step can set a room's volume or pause it.
