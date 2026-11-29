<?php

return [
    'connector_revision' => env('OMCP_CONNECTOR_REVISION', '95f349ad0a624c8b7d8ac6ac35b127b800c0a4e4'),
    'auto_port_start' => (int) env('OMCP_AUTO_PORT_START', 25565),
    'auto_port_end' => (int) env('OMCP_AUTO_PORT_END', 25664),
    'marketplace_keys' => env('OMCP_MARKETPLACE_KEYS', '{}'),
    'console_push_secret' => env('OMCP_CONSOLE_PUSH_SECRET', ''),
    'console_relay_port' => (int) env('OMCP_CONSOLE_PORT', 8766),
    // Use a zone-scoped DNS Read/Edit API token, never a global API key.
    'dns' => [
        'zone' => env('OMCP_DNS_ZONE_ID', ''),
        'domain' => env('OMCP_DNS_BASE_DOMAIN', ''),
        'token' => env('OMCP_DNS_TOKEN', ''),
    ],
];
