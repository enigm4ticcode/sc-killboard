<?php

/*
| Credentials of other services this site talks to.
*/

return [

    'discord' => [
        'client_id' => env('DISCORD_CLIENT_ID'),
        'client_secret' => env('DISCORD_CLIENT_SECRET'),
        'redirect' => env('DISCORD_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/sign-in/discord/callback'),
        'avatar_default_extension' => 'webp',
        // Seconds. Without them a Discord that hangs would hold the few web workers for as long as a request may take.
        'guzzle' => ['connect_timeout' => 3, 'timeout' => 5],
    ],

    // Copies of the database go to this private bucket in Cloudflare R2 (README, "Backups").
    'backups' => [
        'endpoint' => env('BACKUP_ENDPOINT'),
        'bucket' => env('BACKUP_BUCKET'),
        'key' => env('BACKUP_ACCESS_KEY_ID'),
        'secret' => env('BACKUP_SECRET_ACCESS_KEY'),
    ],

    // The key that may write to the public bucket with pilots' pictures (config/killboard.php, "pictures").
    'pictures' => [
        'endpoint' => env('PICTURES_ENDPOINT'),
        'key' => env('PICTURES_ACCESS_KEY_ID'),
        'secret' => env('PICTURES_SECRET_ACCESS_KEY'),
    ],

];
