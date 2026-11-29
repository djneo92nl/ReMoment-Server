<?php

return [
    /*
     * Clients that cannot play FLAC: a case-insensitive part of their User-Agent or X-AV-Client-Info header. They get a
     * second <res> with the MP3 proxy (profile mp3-mid) next to the original, when proxies are enabled. Unverified on hardware.
     */
    'no_flac_clients' => array_filter(array_map('trim', explode(',', (string) env('DLNA_SERVER_NO_FLAC_CLIENTS', 'samsung,lg webos,bravia,xbox,windows-media-player')))),
];
