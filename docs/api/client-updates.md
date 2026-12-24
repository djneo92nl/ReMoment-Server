# Client updates (`/api/client-updates`, `/api/admin/client-updates`)

The server keeps and hands out new versions of client apps and firmware, so a client updates itself over the local network. It only stores and serves: building and signing stay where the keys are (the APK of ReMoment on Moment must always be signed with the same Mac's debug keystore, or Android refuses it).

Code: `Api/ClientUpdateController`, `Domain/Clients/ClientUpdates` (storage), `Domain/Clients/EspImage` (firmware check), `config/client_updates.php` (the client types). Works in every profile. MCP: tool `clients`, actions `updates` and `withdraw_update`; publishing is REST only (it is a file upload).

## Client types

| `{type}` | Client | File | Chip | Largest |
|---|---|---|---|---|
| `moment` | ReMoment on Moment (BeoSound Moment tablet) | `.apk` | | 100 MB |
| `touch-7b` | ReMomentClient, env `ESP32-S3-Touch-LCD-7B` | `.bin` | ESP32-S3 | 6400 KB |
| `touch-es3c28p` | ReMomentClient, env `ES3C28P` | `.bin` | ESP32-S3 | 6400 KB |
| `touch-4848s040` | ReMomentClient, env `ESP32-4848S040` | `.bin` | ESP32-S3 | 6400 KB |
| `cyd-remote` | ReMomentLib example `cyd_remote` | `.bin` | ESP32 | 1920 KB |

A new client is a new row in `config/client_updates.php`. Firmware has **one row per board**, not per project: the boards above share a chip, so the wrong board's build flashes and boots, with a dead screen. The size limit is the board's OTA app slot. A board whose partition table has one app slot (ReMomentPod, ESP-Multi) cannot update over the air at all.

## For clients (open, no token)

```
GET /api/client-updates/{type}/update.json   → the newest release, 404 when there is none
GET /api/client-updates/{type}/{file}        → the file
```

```json
{ "versionCode": 12, "versionName": "0.1.12", "notes": "Faster covers", "file": "moment-12.apk", "apk": "moment-12.apk",
  "size": 734003, "sha256": "…", "md5": "…" }
```

- Update when `versionCode` is **higher** than the client's own build number (Android `versionCode`, firmware `BUILD_NUMBER`). `versionName` and `notes` are for people.
- `file` is relative to the address of `update.json`. `apk` is the same name, sent for an APK only (the updater of ReMoment on Moment reads that key).
- The file has a `Content-Length`, its own MIME type (`application/vnd.android.package-archive` or `application/octet-stream`), an `x-MD5` header and `Range` support. File names carry the version and never change content; `update.json` is sent with `Cache-Control: no-cache`.
- There is no login, like the rest of the client API: anyone on the network can download a release. Do not put secrets (Wi-Fi passwords) in firmware.

### ESP32 over-the-air (OTA)

The device pulls: it reads `update.json`, and Arduino's `HTTPUpdate` writes the file into the unused app slot, checks it against `x-MD5` and restarts into it. The server cannot push. The partition table needs two app slots (`ota_0`, `ota_1`) and `otadata`; a device on another table needs USB once.

```cpp
#include <HTTPClient.h>
#include <HTTPUpdate.h>
#include <ArduinoJson.h>

// base: the server, e.g. "http://192.168.1.10"; type: this board's row above. Does not return after an update.
void check_update(const String &base, const char *type) {
    const String folder = base + "/api/client-updates/" + type + "/";
    HTTPClient http;
    JsonDocument doc;
    http.begin(folder + "update.json");
    const bool ok = http.GET() == 200 && !deserializeJson(doc, http.getString());
    http.end();
    if (!ok || (doc["versionCode"] | 0) <= BUILD_NUMBER) return;

    NetworkClient net;
    if (httpUpdate.update(net, folder + doc["file"].as<const char *>()) == HTTP_UPDATE_FAILED)
        log_e("Update failed: %s", httpUpdate.getLastErrorString().c_str());
}
```

- Raise `BUILD_NUMBER` with every published build and publish with that same number. If the number in the build stays lower than the published one, the device flashes itself again at every check.
- Do not check during playback control or drawing: the download blocks the calling task and flash writes stall the cache.
- None of the firmware does this yet, and it is **unverified on hardware**. The image check was run against real `firmware.bin` builds of the four boards above.

## Publishing (admin token)

See [admin-auth.md](admin-auth.md); `401 unauthenticated` without one.

```
GET    /api/admin/client-updates                         → { data: [{ type, label, format, releases: [Release] }] }, newest release first
POST   /api/admin/client-updates/{type}                  multipart: file, version_code, version_name, notes?   → 201 { data: Release }
DELETE /api/admin/client-updates/{type}/{version_code}   → { status: "ok" }; the release before it is offered again
```

`Release` is `{ version_code, version_name, notes, file, size, sha256, md5, published_at }`.

| Status | When |
|---|---|
| `404 not_found` | unknown type, or no such release |
| `409 version_not_newer` | `version_code` is not higher than the published one |
| `422` | a missing field, `version_code` outside 1 to 2147483647, a file over the type's limit, or not a file of this type |

What is checked: an APK must be a complete zip with an `AndroidManifest.xml`; firmware must be an ESP32 **app** image (`firmware.bin`, not the bootloader or a merged full-flash image) for the type's chip, with a matching SHA-256 at its end. What is **not** checked: that `version_code` is the number inside the file, who signed the APK, and which board a firmware is for.

```bash
printf 'Authorization: Bearer %s\n' "$REMOMENT_ADMIN_TOKEN" | curl --fail-with-body -H @- \
  -F "file=@.pio/build/ESP32-S3-Touch-LCD-7B/firmware.bin" --form-string "version_code=3" --form-string "version_name=0.3.0" \
  "$REMOMENT_SERVER/api/admin/client-updates/touch-7b"
```

(The token goes in through stdin, so it is not in the process list.)

**Withdrawing** stops new installs of a bad release. It does not bring back clients that already installed it: publish a fixed build with a higher number.

## Storage

`storage/app/private/client-updates/{type}/`: the file and a `{version_code}.json` with its facts. The folder is in the app's bind mount, so it survives a new container and an `ansible/deploy.yml` run. The upload is written under a temporary name, renamed, and only then gets its JSON (also by rename); a file without that JSON is never listed or served, so a client cannot see half a release. The three newest releases per type are kept (`keep`), so a client that just read the manifest still gets its file. Releases are **not in the backup**: publish again after a restore.
