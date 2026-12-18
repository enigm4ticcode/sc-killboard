<?php

use Illuminate\Support\Str;

return [

    // Shared by everything that must agree across processes and deploys: rate limits, locks, the scheduler.
    'default' => env('CACHE_STORE', 'database'),

    'stores' => [

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_CACHE_CONNECTION'),
            'table' => 'cache',
            'lock_connection' => env('DB_CACHE_CONNECTION'),
            'lock_table' => 'cache_locks',
        ],

        // On the machine itself, for page data (config/killboard.php, cache_store). Empty after a deploy.
        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/locks'),
        ],

    ],

    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-cache-'),

    // Only plain values and arrays are cached; objects are refused when a cached value is read.
    'serializable_classes' => false,

];
