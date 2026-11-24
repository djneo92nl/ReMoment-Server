<?php

return [

    /*
    |--------------------------------------------------------------------------
    | CD player as a stream source (node role `ripper`, capability `playback`)
    |--------------------------------------------------------------------------
    |
    | The disc in a ReMoment Node's drive is played by the node's ffmpeg and pushed as MP3 to this server's Icecast,
    | like the line-in (config/line_in.php); a speaker with `stream_url` plays the mount. See docs/architecture/node-ripper.md.
    |
    */

    // A CD nobody listens to for this long is stopped.
    'idle_seconds' => (int) env('CD_PLAYER_IDLE_SECONDS', 300),

    // How long a play request waits for the node to bring the mount up.
    'live_wait_seconds' => (int) env('CD_PLAYER_LIVE_WAIT_SECONDS', 25),

    // When the mount is already live and a different track is asked for, how long the node gets to switch.
    'switch_wait_seconds' => (int) env('CD_PLAYER_SWITCH_WAIT_SECONDS', 3),

];
