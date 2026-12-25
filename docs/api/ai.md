# AI assistant

Playlists and moods from a sentence, and the household's listening in words, through the AI provider the admin set up (Gemini, OpenAI, OpenRouter, Ollama, ...). How it works and what leaves the server: [../architecture/ai.md](../architecture/ai.md). Code: `Api\AiController`, `App\Domain\Ai`.

Open like playlists and statistics, no login. Every action counts against one **daily limit** for the household. Offered when `features.ai` is true in `GET /api/info` (a key is set; Standard and Full). Control answers `422 not_available_in_profile`.

An answer can take up to 80 seconds: use a generous client timeout and show progress.

## `GET /api/library/ai`

```json
{ "enabled": true, "shares_names": false, "daily_limit": 50, "used_today": 3 }
```

Offer `method: pick` only when `shares_names` is true.

## `POST /api/library/ai/playlists`

| Field | |
|---|---|
| `prompt` | Required, 3 to 500 characters, any language |
| `kind` | `playlist` (default) or `mood` (own files, a fresh pick on every play, on the Moods shelf) |
| `method` | `rules` (default): a smart playlist whose rules the AI writes. `pick`: a fixed playlist of tracks the AI picks by name; needs `shares_names`, ignored for a mood |
| `limit` | The most tracks, 1 to 500 |

`201`; play it with `play-playlist` like any other playlist:

```json
{ "id": 81, "name": "Rainy Sunday", "description": "Quiet jazz for a slow morning.", "kind": "playlist", "smart": true, "icon": null, "color": null, "track_count": 50, "rules_summary": "Genre is Jazz and Energy at most 45 %, up to 50 tracks" }
```

## `POST /api/devices/{device}/library/play-ai`

Just play: takes the same body as `/ai/playlists`, replaces the device's queue with the result and starts it. **No playlist is saved.** Only tracks this device can play are considered. Counts against the daily limit like the rest; a device that is unreachable or can't play the library is refused before the provider is asked.

```json
{ "status": "ok", "name": "Rainy Sunday", "description": "Quiet jazz for a slow morning.", "queued": 50 }
```

Errors besides those below: `503 unreachable`, `422 unsupported`, `422 not_playable`, `502 driver_error`.

## `POST /api/library/ai/analysis`

`days` (1 to 365, default 90), `scope`, `client` as for [insights](insights.md). The answer is kept for the day and given again without counting; `refresh: true` asks anew.

```json
{ "data": { "days": 90, "generated_at": "2026-12-25T10:00:00+00:00", "summary": "...",
  "observations": [{ "title": "Evenings are yours", "text": "..." }],
  "ideas": [{ "title": "Slow evening", "prompt": "Calm electronic music under 100 BPM" }] } }
```

An idea's `prompt` can be sent to `/ai/playlists` as it is. The text is written by a model and can be wrong: label it as such.

`GET /api/library/ai/analysis` (same parameters) returns today's answer or `{ "data": null }` and never asks the provider.

## Errors

| Status | `error` | |
|---|---|---|
| 422 | `ai_not_configured` | No key is set |
| 422 | `ai_names_not_shared` | `method: pick` while names are not shared |
| 422 | `ai_no_match` | Nothing in the library fits; nothing was created |
| 422 | `ai_not_enough_plays` | Fewer than 20 plays in the period |
| 429 | `ai_daily_limit` | The household's limit is reached, until midnight (server time) |
| 502 | `ai_failed` | The provider refused, failed or was too slow; `message` says which |

MCP: `ai_assistant` (`status`, `create_playlist`, `play`, `analyse_listening`).
