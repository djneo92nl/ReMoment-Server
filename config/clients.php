<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Player clients (docs/architecture/unified-client-model.md, step 2)
    |--------------------------------------------------------------------------
    |
    | A client that declares only open roles (`player`) is approved the moment it registers and gets its player
    | device and token at once, like a ReMoment Player does today. Set to false to make the admin approve those
    | clients too (in /settings/clients); the device is then made on approval.
    |
    */

    'auto_approve_players' => (bool) env('CLIENTS_AUTO_APPROVE_PLAYERS', true),

];
