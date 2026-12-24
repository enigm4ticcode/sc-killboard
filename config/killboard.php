<?php

/*
| Settings of the killboard itself. Nothing in here is secret.
*/

return [

    // Addresses that lead here too, separated by commas. Their visitors are sent to APP_URL, for good: browsers remember
    // it, so list an address only when APP_URL works.
    'other_hosts' => array_filter(array_map(trim(...), explode(',', (string) env('KILLBOARD_OTHER_HOSTS')))),

    // How this site introduces itself when it reads ship and player data from other sites.
    'user_agent' => env('KILLBOARD_USER_AGENT', 'Killboard/2.0'),

    // Pages keep their query results in this cache store. The file store is on the machine itself, so a
    // cached page costs no database query at all. What expired there is deleted by page-cache:prune.
    'cache_store' => env('KILLBOARD_CACHE_STORE', 'file'),

    'feed' => [
        'per_page' => 25,
        'cache_seconds' => 15,
    ],

    'leaderboards' => [
        'positions' => 10,
        // Fresh for the first number of seconds, then refreshed in the background until the second.
        'cache_seconds' => [60, 600],
    ],

    // The lists of addresses for search engines (/sitemap.xml).
    'sitemap' => [
        // The most addresses search engines read from one file.
        'addresses_per_file' => 50000,
        // An hour: search engines ask now and then, and a new pilot is found through the kills pages before that.
        'cache_seconds' => 3600,
    ],

    'app' => [
        // The newest app comes from GitHub (App\Services\AppReleases). These two stand in while GitHub has never named
        // a release; null shows "not yet" on the download page.
        'download_url' => env('KILLBOARD_APP_DOWNLOAD_URL'),
        'version' => env('KILLBOARD_APP_VERSION'),
        // Older apps may not report kills or connect, and show nothing but the update: a forced update. A release
        // whose notes say "Update: forced" raises it to its own version.
        'minimum_version' => env('KILLBOARD_APP_MINIMUM_VERSION', '0.1.0'),
        // Releases are tagged "windows-v1.2.3" (.github/workflows/windows-app.yml). Asked every ten minutes.
        'releases_url' => 'https://api.github.com/repos/enigm4ticcode/sc-killboard/releases',
        'github_timeout' => 10,
        'link_minutes' => 15,
        // Every app uses Game.log alone and leaves the game's telemetry out, until Cloud Imperium Games has made clear
        // whether facts from it may be sent to a site. The terms of use name Game.log as the only source
        // (lang/en/terms.php, "sharing_1"): change them first before you switch this off (README, "Game.log only").
        'log_only' => (bool) env('KILLBOARD_LOG_ONLY', true),
    ],

    // The date of the terms of use (lang/*/terms.php, "updated"). A later date asks everybody to agree again, on the site
    // and in the app, so move it only for a change that matters to people, and say what is new in "agree.changed".
    'terms_version' => '2026-12-24',

    'ingest' => [
        'max_reports' => 50,
        // App\Services\Kills\DailyLimit.
        'max_per_day' => 500,
        // Reports about the same ship this far apart describe the same kill.
        'merge_minutes' => 10,
        // How old a kill may be when it arrives (the app keeps kills while the PC is offline).
        'max_age_days' => 14,
    ],

    // Limits against made-up kills: App\Services\Kills\Standings. They and the one above are described nowhere on
    // purpose, neither on a page nor in the documents.
    'counting' => [
        'most_in_ten_minutes' => 15,
        'most_in_a_day' => 60,
        'most_of_one_victim_in_a_day' => 5,
    ],

    'environments' => ['LIVE', 'HOTFIX', 'PTU', 'EPTU', 'TECH-PREVIEW'],

    'rsi' => [
        'profile_url' => 'https://robertsspaceindustries.com/en/citizens',
        'status_url' => 'https://status.robertsspaceindustries.com/index.json',
        // A pilot's profile is looked up once in this many days, and not more often.
        'refresh_profile_days' => 30,
        // Profiles looked up in a day because of one account's reports.
        'lookups_per_day' => 100,
        // Profile pages and pictures asked of RSI in a minute, by all machines and queue workers together. Ten a minute
        // are 14,400 a day: enough for more than a hundred thousand pilots who are each looked up once a month.
        // People who verify a pilot are counted in it and do not wait; they alone may ask as often again. A minute is
        // one of the clock: at the end of one and the start of the next, RSI can get both minutes' worth in seconds.
        'requests_per_minute' => (int) env('KILLBOARD_RSI_REQUESTS_PER_MINUTE', 10),
        // How long nothing is asked of RSI after it answered "too many requests" or "service unavailable" without
        // saying for how long. When it says so, and that is longer, it gets what it asks for.
        'pause_minutes' => 15,
        'timeout' => 8,
    ],

    // The site's own small copies of pilots' pictures and organizations' emblems, in a public bucket in Cloudflare R2.
    // Its three secrets are in config/services.php. Without them no copy is made and pages show a letter.
    'pictures' => [
        'bucket' => env('PICTURES_BUCKET', 'sc-killboard-pictures'),
        // Where everybody can read the bucket. Pages show pictures from here and from nowhere else.
        'url' => env('PICTURES_URL', 'https://img.sc-killboard.com'),
        // A picture is only ever downloaded from these hosts, which are RSI's own. One that a profile names elsewhere
        // waits, with the copy the site has, and the log names its host once a day: add it here if it is RSI's.
        'hosts' => ['robertsspaceindustries.com', 'cdn.robertsspaceindustries.com', 'media.robertsspaceindustries.com', 'theverse.robertsspaceindustries.com'],
        // Pictures that wait for their copy are worked through this many a minute (pictures:catch-up), so that the
        // look-ups of new pilots keep most of the pace above.
        'catch_up_per_minute' => 3,
    ],

    'ships' => [
        'api_url' => 'https://api.star-citizen.wiki/api/v3/vehicles',
        'wiki_api_url' => 'https://starcitizen.tools/api.php',
        'matrix_url' => 'https://robertsspaceindustries.com/ship-matrix/index',
        // Pictures are only ever downloaded from these hosts.
        'image_hosts' => [
            'media.starcitizen.tools', 'starcitizen.tools', 'cstone.space', 'cdn.star-citizen.wiki',
            'media.robertsspaceindustries.com', 'robertsspaceindustries.com',
        ],
        'retry_days' => 1,
        // Ships nobody has heard of are asked about this often in a day, and this many more every night.
        'lookups_per_day' => 50,
    ],

    'places' => [
        'api_url' => 'https://api.star-citizen.wiki/api/locations',
    ],

    'contact' => env('KILLBOARD_CONTACT', 'zaedra.eve [at] gmail.com'),
    'github_url' => 'https://github.com/enigm4ticcode/sc-killboard',
    // Who makes the site, by the name in the game and the public RSI profile: credited in the footer, on the legal page
    // and to search engines (App\Support\StructuredData). Only a handle, never a real name.
    'author' => ['name' => 'ENIGM4', 'url' => 'https://robertsspaceindustries.com/citizens/ENIGM4'],

    'locales' => [
        'en' => 'English',
        'de' => 'Deutsch',
        'es' => 'Español',
        'fr' => 'Français',
        'ko' => '한국어',
        'ru' => 'Русский',
        'uk' => 'Українська',
        'zh-CN' => '简体中文',
        'zh-TW' => '繁體中文',
    ],

];
