<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends visitors of the site's other addresses (killboard.other_hosts) to the same page at APP_URL, so that people,
 * links and search engines all use one. Only pages: the Windows app keeps working with the address it was built with.
 */
class RedirectToOwnAddress
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() && in_array($request->getHost(), config('killboard.other_hosts'), true)) {
            return redirect()->away(rtrim((string) config('app.url'), '/').$request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
