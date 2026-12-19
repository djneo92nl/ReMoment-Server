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

## Status

Compose files parse and the image builds; a full `compose up` on real hardware has not been done.
