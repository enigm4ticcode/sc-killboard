<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps somebody who is banned from doing more than looking. They stay signed in, or nothing could tell them of the ban
 * and when it ends (resources/js/components/BanNotice.vue).
 */
class NotWhileBanned
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $request->user()?->isBanned() ? to_route('account')->with('error', 'banned') : $next($request);
    }
}
