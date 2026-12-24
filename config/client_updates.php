<?php

/*
| Updates this server hands out to client apps and firmware (docs/api/client-updates.md, App\Domain\Clients\ClientUpdates).
| One row per client type; the key is the `{type}` of the URLs. A new client is a new row. Firmware needs a row per
| board, not per project: a build for one board flashes on another with the same chip and leaves its screen dark.
|
| format: how the file is checked and served, a key of `formats`.
| max_kb: the largest upload; for firmware the size of the board's OTA app slot (its partition table). PHP and the web
|         server stop at 300 MB (docker/frankenphp/php.ini, Caddyfile).
| chip:   firmware only, a key of App\Domain\Clients\EspImage::CHIPS.
*/

return [

    'types' => [
        // ReMoment on Moment: the app on the BeoSound Moment tablet (Android 4.1).
        'moment' => ['label' => 'ReMoment on Moment', 'format' => 'apk', 'max_kb' => 100 * 1024],

        // ReMomentClient, one row per PlatformIO env (default_16MB.csv: two slots of 6400 KB).
        'touch-7b' => ['label' => 'ReMoment Touch 7" (Waveshare ESP32-S3-Touch-LCD-7B)', 'format' => 'esp32', 'chip' => 'esp32s3', 'max_kb' => 6400],
        'touch-es3c28p' => ['label' => 'ReMoment Touch 3.5" (ES3C28P)', 'format' => 'esp32', 'chip' => 'esp32s3', 'max_kb' => 6400],
        'touch-4848s040' => ['label' => 'ReMoment Touch 4" (Guition ESP32-4848S040)', 'format' => 'esp32', 'chip' => 'esp32s3', 'max_kb' => 6400],

        // ReMomentLib's cyd_remote example (min_spiffs.csv: two slots of 1920 KB).
        'cyd-remote' => ['label' => 'ReMoment Remote (ESP32-2432S028R "CYD")', 'format' => 'esp32', 'chip' => 'esp32', 'max_kb' => 1920],
    ],

    'formats' => [
        'apk' => ['extension' => 'apk', 'mime' => 'application/vnd.android.package-archive'],
        'esp32' => ['extension' => 'bin', 'mime' => 'application/octet-stream'],
    ],

    /*
    | Releases kept per type. More than one, so a client that read the manifest just before a new release still gets
    | the file it was promised, and a bad release can be withdrawn.
    */
    'keep' => 3,

];
