# Cloud state

`GET /api/cloud` (Library profile and up; unauthenticated like the rest of the API) tells a client whether this server is
connected to a ReMoment Cloud account and which other servers of that account are online, so an app can show the state
and offer "browse that server".

```json
{ "available": true, "paired": true, "connected": true, "servers": [ { "id": 7, "name": "Living room" } ] }
```

`available` is `false` when the cloud agent is not running (or not configured): then everything else is false/empty. The
list is empty unless `connected`. Connecting and browsing are done in the web settings (Settings > ReMoment Cloud), not
through the API. See [../architecture/cloud.md](../architecture/cloud.md).
