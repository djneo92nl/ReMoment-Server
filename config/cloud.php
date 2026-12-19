<?php

return [
    /*
     * The ReMoment Cloud agent that runs next to this server (the `cloud-agent` compose service, profile `cloud`, or the
     * standalone binary started with -peers). It dials the cloud itself; this server only talks to its local door:
     * status, pairing and the account's other servers. Loopback only: whoever reaches it acts as this server.
     */
    'agent_url' => env('CLOUD_AGENT_URL', 'http://127.0.0.1:7790'),

    // Pre-fills the connect form; the cloud address is entered (or confirmed) there.
    'url' => env('CLOUD_URL', ''),
];
