<?php

namespace App\Http\Middleware;

use App\Enums\AdminRole;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets nobody but the people who run the site see the admin pages (User::$admin_role). To everybody else they do
 * not exist, and those that only a full admin may use ("admin:full") do not exist for a sub-admin.
 *
 * A browser stays signed in for more than a year (Auth::login with "remember"), which is fine for looking at one's own
 * kills and too long for banning people. So an admin has to have come from Discord a short while ago, in this session.
 */
class OnlyAdmins
{
    /** When Discord last said who this is, as a Unix time in the session (DiscordSignInController). */
    public const string SIGNED_IN_AT = 'signed_in_at';

    private const int HOURS = 12;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $role = null): Response
    {
        $has = $request->user()?->admin_role;
        abort_if($has === null || ($role !== null && $has !== AdminRole::from($role)), 404);

        if ((int) $request->session()->get(self::SIGNED_IN_AT) < now()->subHours(self::HOURS)->getTimestamp()) {
            $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : route('admin'));

            return Inertia::location(route('sign-in.discord'));
        }

        return $next($request);
    }
}
