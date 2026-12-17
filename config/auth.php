<?php

use App\Models\User;

/*
| People sign in with Discord only, so there are no passwords to reset or confirm. The Windows app uses the
| "sanctum" guard, which the package adds by itself.
*/

return [

    'defaults' => [
        'guard' => 'web',
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => User::class,
        ],
    ],

];
