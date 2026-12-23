<?php

namespace App\Providers;

use App\Support\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class RateLimitServiceProvider extends ServiceProvider
{
    /** Requests a minute, counted per visitor. */
    private const PER_CLIENT = ['pages' => 240, 'sign-in' => 10, 'agree' => 20, 'search' => 60, 'suggestions' => 120, 'app-link' => 10, 'app-link-poll' => 60, 'app-release' => 30];

    /** Requests a minute, counted per signed-in person. */
    private const PER_USER = ['app-api' => 120, 'connect' => 20, 'verify' => 6, 'channels' => 20, 'feedback' => 6, 'admin' => 120];

    public function boot(): void
    {
        foreach (self::PER_CLIENT as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request): Limit => $name === 'pages' && self::isCached($request)
                ? Limit::none()
                : Limit::perMinute($perMinute)->by(ClientIp::rateLimitKey($request)));
        }

        foreach (self::PER_USER as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute($perMinute)
                ->by('user:'.$request->user()->limitKey()));
        }
    }

    /**
     * The first page of the board comes out of the cache. Counting its visitors would cost more than answering them.
     */
    private static function isCached(Request $request): bool
    {
        return $request->routeIs('home', 'kills.index') && ! $request->anyFilled('cursor', 'system', 'ship');
    }
}
