<?php

/*
| Postgres in production and in Sail, SQLite in memory for the tests.
|
| Connection budget: the Developer plan of Fly Managed Postgres has no pooler and allows 20 connections in all.
| A machine keeps 5 open (4 Octane workers and the queue worker) and opens one or two more for a moment when the
| scheduler runs. During a deploy two machines run side by side: up to 14. That leaves room for the release command and
| a console, and none for more workers (docker/octane/Caddyfile) or a second machine.
*/

return [

    'default' => env('DB_CONNECTION', 'pgsql'),

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            // "fly mpg attach" stores the address of the database as DATABASE_URL.
            'url' => env('DB_URL', env('DATABASE_URL')),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'options' => [
                // Seconds to wait for a connection (PDO's own default is 30): an unreachable database must
                // not hold all of the few workers.
                PDO::ATTR_TIMEOUT => 5,
            ],
        ],

    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

];
