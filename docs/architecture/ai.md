# AI assistant

An optional AI provider makes playlists and moods from a sentence and puts the listening statistics into words. API: [../api/ai.md](../api/ai.md). Off until the admin enters a key at Settings › Services & keys (or `AI_API_KEY`). Decided 2026-12-25: open to everyone with a daily limit, names only when the admin switches them on.

## Provider

`AiClient` speaks one protocol, the OpenAI-compatible `POST {base}/chat/completions`. Another provider is another address, key and model, never another class:

| Provider | API address | Model |
|---|---|---|
| Google Gemini (default) | `https://generativelanguage.googleapis.com/v1beta/openai` | `gemini-flash-lite-latest` (Google moves it to its newest Flash) |
| OpenAI | `https://api.openai.com/v1` | one of its models |
| OpenRouter | `https://openrouter.ai/api/v1` | one of its models |
| Ollama (own network) | `http://<host>:11434/v1` | a model you pulled; any text as the key |

Credentials are the `ai` service of the [credentials layer](credentials.md): `api_key`, `model`, `daily_limit`, `share_names`, base URL; `.env` fallbacks `AI_API_KEY`, `AI_MODEL`, `AI_DAILY_LIMIT`, `AI_SHARE_NAMES`, `AI_BASE_URL` (`config/ai.php`).

- **Structured answers.** The client asks with `response_format` `json_schema`, then `json_object`, then none, going looser on a 400 or 422, and remembers per address and model what worked (a day). The schema is always in the instructions as well. Gemini's page for this endpoint does not document the raw `json_schema` form, hence the fallback.
- **Time.** One call takes at most 40 s, one action 80 s. Octane's 30 s limit is wall-clock time and belongs to the worker thread, so `AiClient::run()` raises it for the action and puts it back.
- **Busy models.** At Gemini's own address a model that is overloaded (503), over its quota (429, counted per model), unknown (404), failing (500) or silent for 15 seconds is followed by `ai.gemini_backup_model`. The last or only model gets 40 seconds, and on a 503 is asked again after 1 and after 3 seconds. The default is the light model: measured on 2026-12-25 it answered in about a second while `gemini-flash-latest` was overloaded.
- **Brief thinking.** `reasoning_effort: low` is sent first and dropped, like the formats, when a provider refuses it.
- **Faults.** The provider's own words go to the log (key removed), a guest sees the kind of problem only.

## What is sent

| | Names off (default) | Names on |
|---|---|---|
| Playlist, mood | the request, smart-playlist fields with the values in this library (genres, countries, release types, languages), number of tracks | also the 150 artists with the most tracks; for `pick` up to 300 tracks (id, artist, title, year) |
| Listening analysis | plays by hour, weekday, source and genre, skip rate, new against repeat, mood and tempo per part of the day | also top artists and tracks, most skipped artists |

Never sent: single plays with their time, device or room names, profiles, file paths, clients.

## Playlists and moods

`PlaylistMaker` has the AI write the **rules** of a smart playlist (`LibraryVocabulary` lists the fields; sound fields only when files were analysed) and the server selects the tracks, so the result refreshes itself and opens in the rule editor. Select values travel as labels (`Rock`) and are turned back into what a rule stores.

- Everything in the answer is data: `SmartPlaylistBuilder::normalize()` drops unknown fields, operators and values, icons and colours must be ones the shipped moods use, text is stripped and capped. No usable rule is "no match", never the whole library.
- Fewer than 10 matches: the AI is asked once to loosen its rules, and the better of the two answers is used.
- `pick` (names on): the rules select a shortlist from one library, the AI picks and orders tracks from it; ids that were not on the list are dropped. The result is an ordinary fixed playlist.

## Just play

`PlaylistMaker::play()` chooses tracks the same way, narrowed to what the device can play (`LibraryPlayback::playableTracks`), and hands them to `LibraryPlayback::playTracks()`, which replaces the queue. Nothing is stored, so there is no refill either.

## Listening analysis

`ListeningAnalyst` sends the totals of [stats](../api/stats.md) and [insights](../api/insights.md) and keeps the answer for the day (cache). It is only made when someone asks, never on a schedule or by opening `/stats`.

## Limit

`Ai::reserve()` counts one action before anything is sent, in the cache, per calendar day; a failed action stays counted since the provider may bill it. An action is one to three answered calls. Clearing the cache resets the count: set a spending limit at the provider as well.

## Web

`/playlists` has "Ask AI" (`Livewire\AiPlaylistMaker`: Create, or Just play on a chosen speaker, the pinned player first), the `/library` banner an ask field beside Shuffle that plays on the pinned player straight away (`Livewire\AiPlay`), `/stats` the "In Words" card (`Livewire\AiListeningAnalysis`) whose ideas become playlists with one click. All are absent without a key.

## Not verified

Tests use fake answers (`tests/Feature/Ai/AiAssistantTest.php`). The quality of the rules a model writes, and Ollama models with small context windows, are untested.
