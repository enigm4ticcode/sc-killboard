<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use App\Http\Requests\PreferencesRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Remembers the chosen language in a cookie, for visitors without an account too.
 */
class PreferencesController extends Controller
{
    private const int YEAR_IN_MINUTES = 60 * 24 * 365;

    public function __invoke(PreferencesRequest $request): RedirectResponse
    {
        $page = $request->pageChosenOn();

        return ($page === null ? back() : redirect($page))
            ->withCookie(cookie(SetLocale::COOKIE, $request->validated('locale'), self::YEAR_IN_MINUTES));
    }
}
