<?php

/**
 * The second site of the application (decision of 2026-12-23): a page on a domain of its own where people offer used
 * technology to the shop. It answers on this host only; empty means there is no such site.
 */
return [
    // The bare host, as `vykup.example.cz`: no scheme, no port, no path.
    'host' => strtolower(trim((string) env('BUYOUT_HOST', ''))),
];
