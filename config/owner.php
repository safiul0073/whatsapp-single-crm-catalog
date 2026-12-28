<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Owner web app (owner_web)
    |--------------------------------------------------------------------------
    |
    | Address of the React app store owners and their team sign in to. Its host
    | must also be listed in SANCTUM_STATEFUL_DOMAINS so its cookie login works.
    |
    */

    'url' => rtrim((string) env('OWNER_WEB_URL', 'http://localhost:5180'), '/'),

];
