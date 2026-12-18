<?php

/*
| Sanctum only serves the tokens of the Windows app here. The website itself uses ordinary sessions.
*/

return [

    // The app API accepts its bearer token and nothing else: no session cookie of a browser.
    'guard' => [],
    'stateful' => [],
    'routes' => false,

    // A connected PC stays connected until its owner disconnects it.
    'expiration' => null,

    'token_prefix' => '',

    'middleware' => [],

];
