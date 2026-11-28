# Device features: the universal engine

Status: **built (2026-11-26), nothing verified on real hardware.** Design background: [devices-pages.md](devices-pages.md) section 6. API: [device-features.md](../api/device-features.md).

A driver contract covers what many devices share; everything unique to one brand used to need a controller and a Livewire section. The catalogue lists every feature of a device in one `FeatureDescriptor` shape, from two layers.

## Layer A: standard operations

`Features\ContractMap` lists, per capability (driver contract), the REST operations it enables (`std.play`, `std.volume`, `std.bass`, ...). Invoking one goes through the REST API with `ApiBridge`, so validation, capability checks and errors are the API's. `FeatureCatalogue` marks each one supported or not with the reason. A test (`test_every_contract_has_an_entry_in_the_map`) fails for a capability with a driver contract and no entry in `ContractMap` (or in `NO_FEATURES`), so a new contract cannot be forgotten.

## Layer B: native features, four sources

Precedence when two sources name the same key: PHP > manifest > custom > introspected.

1. **Introspected** (`Features\Introspectors`), kept in the cache by `FeatureCatalogue::scan()` and never read per request:
   - `AseIntrospector`: the ASE REST API describes itself (`_capabilities`: editable fields, value enums, ranges), so every scalar field of every resource becomes a feature: editable + enum a select, boolean a toggle, number a slider (range from the device), text a text field, anything the device does not allow to change read-only. Built from `ApiMapper::map()` (GET only). A write puts the whole object back and reads it again (the device rejects a partial body, see `BluetoothControls`).
   - `UpnpIntrospector`: each UPnP service publishes actions, argument types, allowed values and ranges (SCPD). An action becomes an `action` feature; an argument-less `Get…`/`List…` a readable one. AVTransport, ConnectionManager and volume/mute are left out (contracts cover them). Needs the stored `upnp_location` (Sonos: its default description URL).
2. **Manifests** (`config/features.php`, `Features\Manifests`): declarative features for APIs that do not describe themselves, chosen by a fragment of the driver class. Shipped: **WiiM** (LinkPlay HTTP API 1.2: firmware, hardware, RSSI, uptime, equaliser on and preset, audio output mode, shutdown timer; `verified: docs`). **Philips Jointspace and Cast have no manifest yet**: both need a read of a real device first (and Jointspace a login), then an entry is enough.
3. **Custom** (`device_features`): an admin makes a feature from the request console ("make this a feature": pick a field of the answer) or `POST …/features/custom`, for one device or every device of its model. Exportable as JSON.
4. **PHP** (`ExposesFeaturesInterface`): the escape hatch for logic a template cannot say. No driver uses it yet.

## Transports

`Features\Transports`: `ase`, `upnp_soap`, `wiim`, `http_json`. A transport always targets the device's own address (the UPnP control URL is checked against it, an `http_json` path may not name a host), uses the driver's own client where there is one (ASE `deviceApiClient()`, `WiimClient`) and holds no secret: a device that needs a login needs its driver, not a manifest.

## Safety

- Reads are free. Introspected, manifest and custom writes start `changes_state` and `untested`.
- `config/features.php` `deny`: patterns that make a feature `dangerous` (reset, factory, firmware, network, wifi, ssid, dhcp, ipv4, pair, delete, ...: admin token in the API, confirmation and a disabled button for guests in the web UI) or leave it out (credentials, sessions, secret, token, psk, api_key). Contract and PHP features are never subject to it. A risk is only ever raised by the list.
- `feature_overrides` (per device or model): hide, relabel, regroup, re-risk, pin, and `household_verified` ("it worked on my hardware"), which shows `verified: household`; a label, never a permission.
- The request console is GET only, to the device's own address, on one of its known ports (or 80, 443); secrets in a JSON answer are replaced. This is the device-lab rule: nothing here writes to a device by itself, and the tests use fake transports.
- A dangerous call writes a `command` event with `source: feature`; every failed or slow call is logged like any driver call.
- A scene may run any feature (`invokeDeviceFeature`); a dangerous one is refused there because a scene has no admin token.

## Not built / to verify

- Introspection has been tested against recorded shapes only: run **Scan device** on a real ASE and a real UPnP device and read the result before trusting any write. The write-back semantics of ASE resources (whole object, then verify) follow `BluetoothControls` and `SoundAdjustmentControls`, which are verified; other resources may differ.
- Nested ASE objects (`ipv4`, lists) and create/delete links are not exposed as features yet; only top-level scalar fields.
- Readable features do not publish to MQTT.
- A JSON feature of a device behind a login (Jointspace) needs a PHP feature or a transport that borrows the driver's client.
