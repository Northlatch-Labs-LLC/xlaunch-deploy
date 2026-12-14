<?php

// Content-Security-Policy sources for the product's own first-party integrations.
// Defaults keep the console working as shipped (Sentry browser SDK, Plausible
// analytics, Pusher websockets); every part is env-overridable so an operator can
// drop or extend a source without touching code. Space-separated CSP source-list
// fragments, appended after 'self'/'unsafe-inline'.
return [
    'script_sources_extra' => env('CSP_SCRIPT_SOURCES_EXTRA', 'https://js.sentry-cdn.com https://analytics.projectxprotocol.dev \'unsafe-eval\''),
    'connect_sources_extra' => env('CSP_CONNECT_SOURCES_EXTRA', 'https://analytics.projectxprotocol.dev https://*.ingest.sentry.io'),
    'style_sources_extra' => env('CSP_STYLE_SOURCES_EXTRA', ''),
    // Third-party provider logos rendered in the panel (Vultr add-server/boarding).
    'img_sources_extra' => env('CSP_IMG_SOURCES_EXTRA', 'https://www.vultr.com'),
    // Websocket host for realtime. Empty = same-origin (covered by 'self').
    'pusher_ws_host' => env('PUSHER_HOST', config('constants.pusher.host')),
];
