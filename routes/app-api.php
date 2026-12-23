<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AgreementController;
use App\Http\Controllers\Api\AppLinkController;
use App\Http\Controllers\Api\KillReportController;
use App\Http\Controllers\Api\ReleaseController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Middleware\VerifyAppSignature;
use Illuminate\Support\Facades\Route;

/*
| The private API of the Windows app (prefix /api/app/v1). Everything except connecting a new app and asking for the
| newest version needs the token the app received when its owner approved it, and the signature of the PC that was
| connected then.
*/

Route::get('/release', ReleaseController::class)->middleware('throttle:app-release')->name('app-api.release.show');
Route::post('/links', [AppLinkController::class, 'store'])->middleware('throttle:app-link')->name('app-api.links.store');
Route::post('/links/token', [AppLinkController::class, 'token'])->middleware('throttle:app-link-poll')->name('app-api.links.token');

Route::middleware(['auth:sanctum', 'ability:report-kills', VerifyAppSignature::class, 'throttle:app-api'])->group(function (): void {
    Route::get('/session', [SessionController::class, 'show'])->name('app-api.session.show');
    Route::delete('/session', [SessionController::class, 'destroy'])->name('app-api.session.destroy');
    Route::delete('/account', [AccountController::class, 'destroy'])->middleware(VerifyAppSignature::ALWAYS)->name('app-api.account.destroy');
    Route::post('/terms', AgreementController::class)->name('app-api.terms.store');
    Route::post('/kills', KillReportController::class)->name('app-api.kills.store');
});
