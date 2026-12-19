# ReMoment Cloud (opt-in)

The server can be listened to from anywhere through the owner's own ReMoment Cloud account. Nothing here is on by
default and the server itself stays account-free: the cloud account lives only in the cloud.

## How it connects

A small agent container (`cloud-agent`, compose profile `cloud`) dials **out** to the cloud, so no port is opened and no
router setting changes. It shares only the read-only surface of this server: `/api/info`, the library browse and search
endpoints, `/stream/{id}` and artwork. Local files only (Spotify and DLNA are never shared), nothing that writes (the one exception is the favourite mark of an album, artist or track), and
nothing from `/settings`, devices or playback control. The cloud enforces the same allow-list again.

The agent source is the `relay/` directory of the ReMoment Cloud repository (checked out next to this one, or set
`CLOUD_AGENT_SRC`).

## Switching it on

1. In the cloud, make a pairing code for your account.
2. Set `CLOUD_URL=https://your-cloud.example` in `.env` (pre-fills the form below; the hub address is derived from it, set `REMOMENT_HUB` to override).
3. `docker compose --profile cloud up -d cloud-agent` (the agent starts unpaired and waits).
4. Open **Settings > ReMoment Cloud** (admin), enter the cloud address and the code, press Connect. The agent stores its token and the cloud address in the `remoment-cloud-agent` volume and reconnects after a restart.

Without the web UI: `docker compose --profile cloud run --rm --no-deps cloud-agent -pair CODE`, then step 3.

To stop sharing: Disconnect on the same page, remove the server in the cloud (the agent signs itself out), or `docker compose stop cloud-agent`.

## Settings > ReMoment Cloud

Admin only, gated by the `library` feature (`settings/cloud` in `config/profile.php`). `App\Domain\Cloud\CloudAgent` talks to the agent's **local door** (`CLOUD_AGENT_URL`, default `http://127.0.0.1:7790`, `config/cloud.php`); this server never talks to the cloud itself:

| Agent route | Used for |
|---|---|
| `GET /status` | `{paired, connected, cloud, remote_id, last_error}`: the page, and one line on the settings index |
| `POST /pair {cloud, code}` | connect with the one-time code |
| `POST /unpair` | disconnect and forget the token |
| `GET /peers`, `GET /peer/{id}/{path}` | the account's other online servers (see below) |

The control routes (the two POSTs) refuse what a web page in a browser could send: they need a JSON body, the `X-Remoment-Control: 1` header and a loopback `Host`. Bind the door to localhost; whoever reaches it acts as this server. The only write the cloud itself can make is the favourite mark of an album, artist or track.

## Several servers, one account

One cloud account can own several servers (home, office). The agent also opens `127.0.0.1:7790` (`/peers`,
`/peer/{id}/...`) so this server's own code can read the account's other servers through the cloud, never another
account's.

### Other servers of the account: browse, play here, copy what you pick

Settings > ReMoment Cloud lists the account's other online servers, each with **Browse**
(`CloudBrowseController`, `/settings/cloud/{peer}/browse`): search or page the other server's library (read API,
`scope=local`, through the agent's `/peer/{id}/...`) and open an album.

- **Play here:** a device on *this* server's network cannot reach the other server, so this server hands the device a
  signed URL on itself, `/cloud-stream/{peer}/{remote}` (`CloudStreamController`, `signed`, 6 hours, no login, like
  `/stream/{track}`), and passes the bytes through from the agent's `/peer/{id}/stream/{track}`, `Range` included. The title the device shows is "Title · server name", so Now Playing says where it comes from. Nothing
  is stored; the device driver gets it through `playStreamUrl` (so any device with that interface: UPnP, Sonos, B&O,
  ReMoment players). The route parameter is `{remote}`, not `{track}`: `{track}` is bound to the local Track model.
- **Copy what you pick:** tick tracks, "Copy the ticked tracks to this server" (`CloudImport`) queues one `ImportItem`
  (kind `cloud`) per track and the usual `AcquireFile` job downloads it from the agent's door into the library. The file
  type comes from the stream's `Content-Type` (a track whose type is not a known audio type is skipped, not guessed); this
  server reads the tags and analyses the file itself. No admin route of the other server is used (the cloud does not allow
  them), so unlike the peer import (Settings > Other servers) the other server's analysis is not copied.

### Automatic copy (a pull)

On a server's Browse page, "Copy new music from this server automatically" adds it to the setting `cloud_mirror_peers`.
`cloud:mirror` (hourly, only when something is switched on and the server is online) takes the newest albums, queues the
tracks this library does not have (same artist and title, case-insensitive) through `CloudImport`, at most 50 per run.
Nothing is uploaded to this server; it pulls through the agent. The same run copies the other server's favourite
tracks as favourites here (for tracks this library has; it only adds marks, an unfavourite is never carried over). Both
servers switch it on to sync both ways.

## Planned: servers that share the work (not built)

Requested by the owner; each part is an opt-in setting, off by default.

- **Analysis on another server.** A small server that only holds the library (a Pi, the `library` profile) hands the audio
  analysis to a stronger server of the same account (the `large`/analytics profile): the strong server fetches the file
  through its agent (`/peer/{id}/stream/{track}`, read-only, like the copy above), analyses it and sends the result back.
  The result must come back through something the cloud allows; today it allows no write but the favourite mark, so this
  needs a deliberate, separately approved new write (a narrow "analysis result" call, not a general one) or a pull
  model where the small server asks the strong one for results by track hash.
- **Automatic copy** is built as a pull (above): the receiving server switches it on.

## Status

Compose files parse and the image builds; a full `compose up` on real hardware has not been done.
