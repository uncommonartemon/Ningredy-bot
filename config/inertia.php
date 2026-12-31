<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pages
    |--------------------------------------------------------------------------
    |
    | The page components stand in resources/js/Pages, with a capital letter,
    | while the package looks for them in resources/js/pages. Windows does not
    | tell the two apart; Linux, where the shop runs, does, and every test
    | that names the component of a page failed there.
    |
    */

    'pages' => [

        'ensure_pages_exist' => false,

        'paths' => [resource_path('js/Pages')],

        'extensions' => ['vue'],

    ],

    /*
    |--------------------------------------------------------------------------
    | DevTools
    |--------------------------------------------------------------------------
    |
    | Left to itself the package records every web request to disk whenever
    | APP_ENV is local, the admin's sign-in included, and serves the records
    | to anyone who asks. An installation made from .env.example is local,
    | so the recorder is off here and no setting of .env turns it on
    | (decision of 2026-12-30).
    |
    */

    'devtools' => [

        'enabled' => false,

    ],

];
