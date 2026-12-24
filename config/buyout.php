<?php

/**
 * The second site of the application (decision of 2026-12-23): a page on a domain of its own where people offer used
 * technology to the shop. It answers on this host only; empty means there is no such site.
 */
return [
    // The bare host, as `vykup.example.cz`: no scheme, no port, no path.
    'host' => strtolower(trim((string) env('BUYOUT_HOST', ''))),

    // How many requests have their pictures opened at one time, and how long the next one waits for its turn. The picture
    // library takes its memory past PHP's memory_limit - about 300 MB for the largest picture - and the page shares its
    // php-fpm workers with the shop.
    'photos_at_once' => 2,
    'photos_wait_seconds' => 10,
];
