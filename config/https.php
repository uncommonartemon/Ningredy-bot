<?php

/**
 * The site answers over https only (decision of 2026-12-30). What it stands on is App\Services\Support\SiteHttps.
 */
return [
    // Whether a request the proxy in front marks as plain http is led to https, and whether browsers are told to remember it.
    // Empty: on when APP_URL is https. HTTPS_ONLY=false in .env turns both off - the way out when a change of the tunnel
    // makes every address lead to itself (after `php artisan config:clear`, where the configuration is cached).
    'only' => env('HTTPS_ONLY'),

    // For how many seconds a browser keeps to https by itself (Strict-Transport-Security). A day; raised once it has proved itself.
    'remember_seconds' => (int) env('HTTPS_REMEMBER_SECONDS', 86400),
];
