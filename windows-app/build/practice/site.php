<?php

/*
| The website for build/practice/start.sh, with one difference: "Continue with Discord" signs a made-up person in.
| It is a router for PHP's own web server on this computer. The image of the real site does not contain this folder.
*/

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

$public = realpath(__DIR__.'/../../../public');
$path = urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

if (PHP_SAPI !== 'cli-server' || ! in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true)) {
    exit(1);
}

if ($path !== '/' && is_file($public.$path) && ! str_ends_with($path, '.php')) {
    return false;
}

require $public.'/../vendor/autoload.php';

$app = require $public.'/../bootstrap/app.php';

$app->booted(function () use ($app): void {
    $app['config']->set(['services.discord.client_id' => 'practice', 'services.discord.client_secret' => 'practice']);

    // Registered last, so it takes the place of the real one.
    Route::middleware('web')->get('/sign-in/discord', function (Request $request) {
        Auth::login(User::query()->firstOrCreate(['discord_id' => '900000000000000001'], ['name' => 'Practice Pilot']));
        $request->session()->regenerate();

        return redirect()->intended(route('app'));
    });
});

$app->handleRequest(Request::capture());
