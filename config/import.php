<?php

/*
| Library import (docs/architecture/import-and-dlna-server.md): files copied into the local library from a DLNA
| server (and later from another ReMoment server).
*/
return [
    // Files fetched at once per source, so a small NAS or Pi is not hammered.
    'concurrency' => (int) env('IMPORT_CONCURRENCY', 2),

    // A bulk import refuses to start when the planned bytes leave less than this free on the library location.
    'min_free_mb' => (int) env('IMPORT_MIN_FREE_MB', 1024),

    // Owner decision 2026-11-28: a source that only offers a transcode is accepted (the setting `import_allow_transcodes` overrides).
    'allow_transcodes' => (bool) env('IMPORT_ALLOW_TRANSCODES', true),

    // Seconds a single file download may take.
    'timeout' => (int) env('IMPORT_TIMEOUT', 1800),
];
