<?php

use Illuminate\Support\Str;

return [

    'driver' => env('SESSION_DRIVER', 'database'),

    // Minutes without a visit until the session ends.
    'lifetime' => (int) env('SESSION_LIFETIME', 120),
    'expire_on_close' => env('SESSION_EXPIRE_ON_CLOSE', false),

    'encrypt' => env('SESSION_ENCRYPT', false),

    'files' => storage_path('framework/sessions'),
    'connection' => env('SESSION_CONNECTION'),
    'table' => env('SESSION_TABLE', 'sessions'),
    'store' => env('SESSION_STORE'),

    // Old sessions are deleted on 2 of 100 requests that use a session. Most use none (StartSessionWhenNeeded), so
    // they are also deleted every hour (routes/console.php).
    'lottery' => [2, 100],

    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug((string) env('APP_NAME', 'laravel')).'-session'
    ),
    'path' => env('SESSION_PATH', '/'),
    'domain' => env('SESSION_DOMAIN'),

    // Sent over https only. Local development on plain http turns this off (.env.example).
    'secure' => env('SESSION_SECURE_COOKIE', true),

    // Out of reach for scripts, and not sent along with another site's forms.
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,

    'serialization' => 'json',

];
