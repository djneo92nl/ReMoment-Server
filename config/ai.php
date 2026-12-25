<?php

/*
| AI assistant (docs/architecture/ai.md): one OpenAI-compatible chat endpoint. The key, model, address and limits are normally
| set at Settings › Services & keys; these are the .env fallbacks.
*/

return [
    'api_key' => env('AI_API_KEY'),
    'model' => env('AI_MODEL', 'gemini-flash-lite-latest'),
    'base_url' => env('AI_BASE_URL'),

    // Asked instead when the model above is overloaded, slow or over its quota (Google counts that per model). Only at Gemini's own address.
    'gemini_backup_model' => 'gemini-flash-latest',

    // AI actions per day for the whole household (a playlist, a mood or an analysis is one action).
    'daily_limit' => env('AI_DAILY_LIMIT', 50),

    // Whether artist and track names may be sent to the provider. Off: only the request, genres, tags and totals.
    'share_names' => env('AI_SHARE_NAMES', ''),

    // Seconds one call may take (the shorter one while there is a backup model to turn to), and all calls of one action together.
    'timeout' => 40,
    'timeout_with_backup' => 15,
    'budget' => 80,
];
