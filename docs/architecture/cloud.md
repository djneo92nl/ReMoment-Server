# ReMoment Cloud (opt-in)

The server can be listened to from anywhere through the owner's own ReMoment Cloud account. Nothing here is on by
default and the server itself stays account-free: the cloud account lives only in the cloud.

## How it connects

A small agent container (`cloud-agent`, compose profile `cloud`) dials **out** to the cloud, so no port is opened and no
router setting changes. It shares only the read-only surface of this server: `/api/info`, the library browse and search
endpoints, `/stream/{id}` and artwork. Local files only (Spotify and DLNA are never shared), nothing that writes, and
nothing from `/settings`, devices or playback control. The cloud enforces the same allow-list again.

The agent source is the `relay/` directory of the ReMoment Cloud repository (checked out next to this one, or set
`CLOUD_AGENT_SRC`).

## Switching it on

1. In the cloud, make a pairing code for your account.
2. Set `CLOUD_URL=https://your-cloud.example` in `.env` (the hub address is derived from it; set `REMOMENT_HUB` to override).
3. `docker compose --profile cloud build cloud-agent`
4. `docker compose --profile cloud run --rm cloud-agent -pair CODE` (stores a token in the `remoment-cloud-agent` volume)
5. `docker compose --profile cloud up -d cloud-agent`

To stop sharing: remove the server in the cloud (the agent signs itself out) or `docker compose stop cloud-agent`.

## Several servers, one account

One cloud account can own several servers (home, office). The agent also opens `127.0.0.1:7790` (`/peers`,
`/peer/{id}/...`) so this server's own code can read the account's other servers through the cloud, never another
account's.

## Status

Compose files parse and the image builds; a full `compose up` on real hardware has not been done.
