# Peer requests (the approval handshake between two ReMoment servers)

Decision of 2026-11-28: servers pair by an **approval handshake**, not by typing the admin password on a second machine. The importing server asks, the source's admin approves in the web UI, the importer collects an ordinary admin token (revocable under Settings > Admin & Apps). The importing side that uses the token (peers, `kind=remoment` import) is **not built yet**; the source side and the handshake are. Standard and Full profiles.

1. `POST /api/peer-requests { name }` (open, 10 per minute per IP) → `202 { id, secret, status: "pending", expires_in: 3600 }`. The `secret` is shown once; at most ten undecided requests wait (`429`).
2. The admin sees the request on **Settings > Admin & Apps** ("Servers asking for access": name, when, from which address) and approves or denies; or `GET /api/admin/peer-requests`, `POST /api/admin/peer-requests/{id}/approve|deny` (admin token), MCP `import_library` actions `peer_requests`, `approve_peer`, `deny_peer`.
3. The importer polls `GET /api/peer-requests/{id}` with the header `X-Peer-Secret`: `{ status: pending | denied | expired }`, or `{ status: "approved", token }` **once**; later polls say the token was handed out. A wrong id or secret is `404`. An undecided request expires after 60 minutes.

Approving issues a normal `AdminToken` named "Import peer: {name}": it is **not** limited to the export routes (the admin token model has no scopes), so approve only a server you recognise, and sign it out under Settings > Admin & Apps when done. Changing the admin password signs every token out, peers included. The token is stored encrypted until collected, then removed from the request.
