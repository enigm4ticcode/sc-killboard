<?php

namespace App\Http\Middleware;

use App\Services\Terms;
use Closure;
use Illuminate\Http\Request;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes somebody who is signed in, and has not agreed to the terms of use that apply now, to the page that asks for it.
 * They come back to where they were going. New accounts have agreed before there is an account (AgreementController), so
 * this is for the ones from before, and for everybody when the terms change.
 *
 * Open to them stay the terms themselves and what they need to say no: signing out and deleting the account.
 */
class AsksForAgreement
{
    private const array OPEN = [
        'agree', 'agree.*', 'terms', 'legal', 'preferences', 'sign-in', 'sign-in.*', 'sign-out', 'account.destroy',
        // Asked with every letter that somebody types, and the same for everybody.
        'search.suggestions',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs(...self::OPEN) || $request->user() === null || Terms::areAgreedBy($request->user())) {
            return $next($request);
        }

        // A page that asks for news by itself, perhaps in another tab, is not where they were going.
        if (self::isAskedByAPage($request) && $request->session()->has('url.intended')) {
            return to_route('agree');
        }

        return redirect()->guest(route('agree'));
    }

    private static function isAskedByAPage(Request $request): bool
    {
        return $request->hasHeader(Header::PARTIAL_COMPONENT) || $request->header('Purpose') === 'prefetch';
    }
}
