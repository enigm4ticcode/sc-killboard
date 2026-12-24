<?php

use App\Enums\ChannelPurpose;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin;
use App\Http\Controllers\AgreementController;
use App\Http\Controllers\AppPageController;
use App\Http\Controllers\ChannelHandoverController;
use App\Http\Controllers\ChannelInvitationController;
use App\Http\Controllers\ConnectAppController;
use App\Http\Controllers\DiscordChannelController;
use App\Http\Controllers\DiscordSignInController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\HowKillsCountController;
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
use App\Http\Controllers\TermsController;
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
    Route::get('/join/{code}', [ChannelInvitationController::class, 'show'])->name('join');
});

Route::get('/leaderboards', LeaderboardController::class)->name('leaderboards');
Route::get('/search', SearchController::class)->middleware('throttle:search')->name('search');
Route::get('/search/suggestions', SearchSuggestionController::class)->middleware('throttle:suggestions')->name('search.suggestions');
Route::get('/app', AppPageController::class)->name('app');
Route::get('/how-kills-count', HowKillsCountController::class)->name('how');
Route::get('/legal', LegalController::class)->name('legal');
Route::get('/terms', TermsController::class)->name('terms');
Route::post('/preferences', PreferencesController::class)->name('preferences');
Route::get('/feedback', [FeedbackController::class, 'show'])->name('feedback');

Route::middleware('throttle:sign-in')->group(function (): void {
    Route::get('/sign-in', [DiscordSignInController::class, 'show'])->name('sign-in');
    Route::get('/sign-in/discord', [DiscordSignInController::class, 'redirect'])->name('sign-in.discord');
    Route::get('/sign-in/discord/callback', [DiscordSignInController::class, 'callback'])->name('sign-in.callback');
    Route::get('/feedback/sign-in', [FeedbackController::class, 'signIn'])->name('feedback.sign-in');
    Route::get('/join/{code}/sign-in', [ChannelInvitationController::class, 'signIn'])->name('join.sign-in');
});

// Whoever comes here is on the way in: no account yet, or not allowed to use it before they agree (AsksForAgreement).
Route::middleware('throttle:agree')->group(function (): void {
    Route::get('/agree', [AgreementController::class, 'show'])->name('agree');
    Route::post('/agree', [AgreementController::class, 'store'])->name('agree.store');
    Route::delete('/agree', [AgreementController::class, 'destroy'])->name('agree.destroy');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/sign-out', [DiscordSignInController::class, 'destroy'])->name('sign-out');

    Route::get('/account', [AccountController::class, 'show'])->name('account');
    Route::delete('/account', [AccountController::class, 'destroy'])->name('account.destroy');
    Route::delete('/account/apps/{token}', [AccountController::class, 'disconnectApp'])->whereNumber('token')->name('account.apps.destroy');

    Route::middleware('throttle:channels')->group(function (): void {
        Route::get('/account/discord/choose', [DiscordChannelController::class, 'choose'])->middleware('not-banned')->name('account.discord.choose');
        Route::post('/join/{code}', [ChannelInvitationController::class, 'store'])->middleware('not-banned')->name('join.store');

        Route::delete('/account/discord/ended/{ended}', [DiscordChannelController::class, 'clear'])->whereNumber('ended')->name('account.discord.clear');

        Route::prefix('/account/discord/{channel}')->whereNumber(['channel', 'guest'])->group(function (): void {
            Route::patch('/', [DiscordChannelController::class, 'rename'])->middleware('not-banned')->name('account.discord.rename');
            Route::delete('/', [DiscordChannelController::class, 'destroy'])->name('account.discord.destroy');
            Route::post('/invitation', [DiscordChannelController::class, 'invite'])->middleware('not-banned')->name('account.discord.invite');
            Route::delete('/guests/{guest}', [DiscordChannelController::class, 'dismiss'])->name('account.discord.dismiss');
            Route::delete('/visit', [DiscordChannelController::class, 'leave'])->name('account.discord.leave');
            Route::post('/guests/{guest}/offer', [ChannelHandoverController::class, 'offer'])->middleware('not-banned')->name('account.discord.offer');
            Route::delete('/offer', [ChannelHandoverController::class, 'takeBack'])->name('account.discord.offer.take-back');
            Route::post('/visit/offer', [ChannelHandoverController::class, 'accept'])->middleware('not-banned')->name('account.discord.offer.accept');
            Route::delete('/visit/offer', [ChannelHandoverController::class, 'decline'])->name('account.discord.offer.decline');
        });
    });

    Route::post('/feedback', [FeedbackController::class, 'store'])->middleware(['throttle:feedback', 'not-banned'])->name('feedback.store');

    Route::middleware('throttle:connect')->group(function (): void {
        Route::get('/connect', [ConnectAppController::class, 'show'])->name('connect');
        Route::post('/connect', [ConnectAppController::class, 'store'])->name('connect.store');
    });

    Route::get('/verify', [VerifyPilotController::class, 'show'])->name('verify');
    Route::post('/verify', [VerifyPilotController::class, 'store'])->middleware(['throttle:verify', 'not-banned'])->name('verify.store');
});

// For the people who run the site. To everybody else these addresses do not exist (OnlyAdmins). A sub-admin may look
// people up, ban and unban them; the rest is for full admins.
Route::middleware(['auth', 'admin', 'throttle:admin'])->prefix('admin')->group(function (): void {
    Route::get('/', [Admin\AccountController::class, 'index'])->name('admin');

    Route::prefix('accounts/{account}')->group(function (): void {
        Route::get('/', [Admin\AccountController::class, 'show'])->name('admin.accounts.show');
        Route::post('/ban', [Admin\AccountController::class, 'ban'])->name('admin.accounts.ban');
        Route::delete('/ban', [Admin\AccountController::class, 'unban'])->name('admin.accounts.unban');
    });

    Route::get('/kills/{kill}', [Admin\KillController::class, 'show'])->whereNumber('kill')->name('admin.kills.show');
});

Route::middleware(['auth', 'admin:full', 'throttle:admin'])->prefix('admin')->group(function (): void {
    Route::prefix('accounts/{account}')->group(function (): void {
        Route::post('/sub-admin', [Admin\RoleController::class, 'store'])->name('admin.accounts.sub-admin.store');
        Route::delete('/sub-admin', [Admin\RoleController::class, 'destroy'])->name('admin.accounts.sub-admin.destroy');
        Route::post('/protection', [Admin\ProtectionController::class, 'store'])->name('admin.accounts.protection.store');
        Route::delete('/protection', [Admin\ProtectionController::class, 'destroy'])->name('admin.accounts.protection.destroy');
        Route::delete('/reports', [Admin\AccountController::class, 'removeReports'])->name('admin.accounts.reports.destroy');
        Route::delete('/suspicious-kills', [Admin\AccountController::class, 'removeSuspicious'])->name('admin.accounts.suspicious.destroy');
    });

    Route::delete('/kills/{kill}', [Admin\KillController::class, 'destroy'])->whereNumber('kill')->name('admin.kills.destroy');

    Route::get('/feedback', Admin\FeedbackController::class)->name('admin.feedback');
    Route::get('/log', Admin\LogController::class)->name('admin.log');

    Route::get('/discord', [Admin\DiscordController::class, 'show'])->name('admin.discord');
    Route::get('/discord/log/choose', [Admin\DiscordController::class, 'chooseLog'])->name('admin.discord.log.choose');
    Route::post('/discord/feedback', [Admin\DiscordController::class, 'saveFeedback'])->name('admin.discord.feedback.store');
    Route::post('/discord/{purpose}/test', [Admin\DiscordController::class, 'test'])
        ->whereIn('purpose', [ChannelPurpose::Feedback, ChannelPurpose::Log])->name('admin.discord.test');
    Route::delete('/discord/{purpose}', [Admin\DiscordController::class, 'destroy'])
        ->whereIn('purpose', [ChannelPurpose::Feedback, ChannelPurpose::Log])->name('admin.discord.destroy');
});

// Addresses of the old site that people may have bookmarked.
Route::redirect('/how-it-works', '/app', 301);
Route::redirect('/services/upload-log', '/app', 301);
Route::redirect('/services/verification', '/verify', 301);
Route::redirect('/profile', '/account', 301);
