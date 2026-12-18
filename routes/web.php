<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AppPageController;
use App\Http\Controllers\ConnectAppController;
use App\Http\Controllers\DiscordSignInController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\KillController;
use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PlaceController;
use App\Http\Controllers\PlayerController;
use App\Http\Controllers\PreferencesController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SearchSuggestionController;
use App\Http\Controllers\ShipController;
use App\Http\Controllers\VerifyPilotController;
use Illuminate\Support\Facades\Route;

// These read the database for every visit, so a visitor gets many of them but not endlessly many. Not counted is the
// first page of the board, which is cached (RateLimitServiceProvider).
Route::middleware('throttle:pages')->group(function (): void {
    Route::get('/', HomeController::class)->name('home');
    Route::get('/kills', [KillController::class, 'index'])->name('kills.index');
    Route::get('/kills/{kill}', [KillController::class, 'show'])->whereNumber('kill')->name('kills.show');
    Route::get('/players/{name}', PlayerController::class)->name('players.show');
    Route::get('/organizations/{organization}', OrganizationController::class)->name('organizations.show');
    Route::get('/ships/{ship}', ShipController::class)->name('ships.show');
    Route::get('/systems/{system}', PlaceController::class)->name('systems.show');
    Route::get('/systems/{system}/{place}', PlaceController::class)->name('places.show');
});

Route::get('/leaderboards', LeaderboardController::class)->name('leaderboards');
Route::get('/search', SearchController::class)->middleware('throttle:search')->name('search');
Route::get('/search/suggestions', SearchSuggestionController::class)->middleware('throttle:suggestions')->name('search.suggestions');
Route::get('/app', AppPageController::class)->name('app');
Route::get('/legal', LegalController::class)->name('legal');
Route::post('/preferences', PreferencesController::class)->name('preferences');

Route::middleware('throttle:sign-in')->group(function (): void {
    Route::get('/sign-in', [DiscordSignInController::class, 'show'])->name('sign-in');
    Route::get('/sign-in/discord', [DiscordSignInController::class, 'redirect'])->name('sign-in.discord');
    Route::get('/sign-in/discord/callback', [DiscordSignInController::class, 'callback'])->name('sign-in.callback');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/sign-out', [DiscordSignInController::class, 'destroy'])->name('sign-out');

    Route::get('/account', [AccountController::class, 'show'])->name('account');
    Route::delete('/account', [AccountController::class, 'destroy'])->name('account.destroy');
    Route::delete('/account/apps/{token}', [AccountController::class, 'disconnectApp'])->whereNumber('token')->name('account.apps.destroy');

    Route::middleware('throttle:connect')->group(function (): void {
        Route::get('/connect', [ConnectAppController::class, 'show'])->name('connect');
        Route::post('/connect', [ConnectAppController::class, 'store'])->name('connect.store');
    });

    Route::get('/verify', [VerifyPilotController::class, 'show'])->name('verify');
    Route::post('/verify', [VerifyPilotController::class, 'store'])->middleware('throttle:verify')->name('verify.store');
});

// Addresses of the old site that people may have bookmarked.
Route::redirect('/how-it-works', '/app', 301);
Route::redirect('/services/upload-log', '/app', 301);
Route::redirect('/services/verification', '/verify', 301);
Route::redirect('/profile', '/account', 301);
