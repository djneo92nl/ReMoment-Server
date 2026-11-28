# Device features (the catalogue)

Everything a device can do or tell, in one list, whatever the driver. Design and engine: [device-features.md](../architecture/device-features.md). Contract: `openapi.yaml` (operationIds `listDeviceFeatures`, `getDeviceFeature`, `readDeviceFeature`, `invokeDeviceFeature`, and the admin ones). MCP: `device_features`. A scene step can run any feature (`invokeDeviceFeature` with `key`).

| Endpoint | Auth | |
|---|---|---|
| `GET /api/devices/{id}/features?group=&include_unsupported=1` | open | `{data: [Feature], scanned}`, only what the device has (unsupported ones with `include_unsupported`); the transport `spec` only with the admin token |
| `GET /api/devices/{id}/features/{key}` | open | one feature |
| `GET /api/devices/{id}/features/{key}/value` | open | the current value, asked from the device now: `{key, value}` |
| `POST /api/devices/{id}/features/{key}` | open; `dangerous` needs admin | `{"params": {...}}` → `{status: "ok", key, value}` |
| `POST /api/admin/devices/{id}/features/scan` | admin | reads what the device says about itself (GET only), keeps it: `{count, sources}` |
| `POST /api/admin/devices/{id}/console` | admin | `{path, port?, https?}`: one GET to the device |
| `POST /api/admin/devices/{id}/features/custom` | admin | make a feature (`scope: device\|model`) |
| `DELETE /api/admin/devices/{id}/features/custom/{key}` | admin | |
| `PUT /api/admin/devices/{id}/features/override/{key}` | admin | `hidden`, `pinned`, `label`, `group`, `risk`, `household_verified`, `scope` |
| `GET` / `POST /api/admin/devices/{id}/features/export` / `import` | admin | custom features as JSON, to share |

## Feature

`key` (stable; `std.*` contract operations, `ase.<path>.<field>`, `upnp.<Service>.<Action>`, `wiim.*`, `custom.*`), `label`, `group`, `kind` (`button`, `toggle`, `number`, `select`, `text`, `readonly`, `action`), `layer` (`standard`, `native`), `source` (`contract`, `php`, `manifest`, `custom`, `introspected`), `readable`, `writable`, `risk` (`safe`, `changes_state`, `dangerous`), `verified` (`hardware`, `household`, `docs`, `untested`), `params` (`name => {type, label?, min?, max?, step?, options?, required?, default?, hidden?}`), `supported` and `reason`.

A toggle, number, select or text feature takes `{"params": {"value": ...}}`; an action takes its own parameters. Parameters are checked against the descriptor before anything is sent: unknown names, missing required ones, a wrong type, a number out of range or a value not in `options` are `422 invalid`.

Errors: `404 not_found` (no such feature), `422 unsupported` (the device does not support it, or it is read-only / not readable), `422 invalid`, `403 forbidden` (`dangerous` without the admin token), `502 driver_error`.

`verified: untested` means nobody tried the feature on real hardware; `household` means an admin marked that it worked on theirs (a label, never a permission).
