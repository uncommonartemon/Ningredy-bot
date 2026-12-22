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

];
