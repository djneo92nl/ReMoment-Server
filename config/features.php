<?php

/*
 * The feature catalogue (docs/architecture/devices-pages.md, section 6; docs/architecture/device-features.md).
 *
 * `deny` are the patterns (matched case-insensitively against a feature's key, label and request path) that make a
 * feature `dangerous` (admin token, confirmation in the web UI) or, under `hide`, leave it out of the catalogue
 * altogether. They are the safety net for features nobody wrote by hand: introspected and custom ones.
 *
 * `manifests` are declarative features for APIs that do not describe themselves. One entry per driver (a fragment of
 * the driver class name), optional `models`, and per feature: key, label, group, kind (button, toggle, number,
 * select, text, readonly, action), transport (wiim, http_json), `read` and `request` (transport specific, with
 * `{param}` placeholders), `params`, risk (safe, changes_state, dangerous), verified (docs, untested).
 */
return [
    'deny' => [
        'dangerous' => ['reset', 'factory', 'firmware', 'update', 'upgrade', 'reboot', 'shutdown', 'password', 'passphrase', 'network', 'wifi', 'wireless/networks', 'ssid', 'dhcp', 'ipv4', 'pair', 'delete', 'format'],
        'hide' => ['credentials', 'sessions', 'secret', 'token', 'psk', 'api_key', 'apikey'],
    ],

    'manifests' => [
        // LinkPlay HTTP API 1.2 (docs/architecture/wiim.md): documented, not verified on a device by this app.
        'Wiim' => [
            'transport' => 'wiim',
            'features' => [
                ['key' => 'wiim.status.firmware', 'label' => 'Firmware', 'group' => 'Device', 'kind' => 'readonly', 'read' => ['command' => 'getStatusEx', 'pointer' => '/firmware'], 'verified' => 'docs'],
                ['key' => 'wiim.status.hardware', 'label' => 'Hardware', 'group' => 'Device', 'kind' => 'readonly', 'read' => ['command' => 'getStatusEx', 'pointer' => '/hardware'], 'verified' => 'docs'],
                ['key' => 'wiim.status.rssi', 'label' => 'Wi-Fi signal (RSSI)', 'group' => 'Device', 'kind' => 'readonly', 'read' => ['command' => 'getStatusEx', 'pointer' => '/RSSI'], 'verified' => 'docs'],
                ['key' => 'wiim.status.uptime', 'label' => 'Uptime (seconds)', 'group' => 'Device', 'kind' => 'readonly', 'read' => ['command' => 'getStatusEx', 'pointer' => '/uptime'], 'verified' => 'docs'],
                ['key' => 'wiim.eq.enabled', 'label' => 'Equaliser on', 'group' => 'Sound', 'kind' => 'toggle',
                    'read' => ['command' => 'EQGetStat', 'pointer' => '/EQStat', 'map' => ['On' => true, 'Off' => false]],
                    'request' => ['command' => '{value}', 'values' => [true => 'EQOn', false => 'EQOff']], 'risk' => 'changes_state', 'verified' => 'docs'],
                ['key' => 'wiim.eq.preset', 'label' => 'Equaliser preset', 'group' => 'Sound', 'kind' => 'action',
                    'params' => ['name' => ['type' => 'string', 'label' => 'Preset name', 'required' => true]],
                    'request' => ['command' => 'EQLoad:{name}'], 'risk' => 'changes_state', 'verified' => 'docs'],
                ['key' => 'wiim.output.mode', 'label' => 'Audio output mode', 'group' => 'Sound', 'kind' => 'readonly', 'read' => ['command' => 'getNewAudioOutputHardwareMode', 'pointer' => '/hardware'], 'verified' => 'docs'],
                ['key' => 'wiim.sleep.read', 'label' => 'Shutdown timer (seconds)', 'group' => 'Power', 'kind' => 'readonly', 'read' => ['command' => 'getShutdown'], 'verified' => 'docs'],
            ],
        ],
    ],
];
