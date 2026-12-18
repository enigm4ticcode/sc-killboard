<?php

namespace App\Http\Middleware;

use App\Support\ClientIp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes $request->ip() the visitor's address as the edge verified it, for everything that runs after this
 * middleware (rate limits, the sessions table). The connection itself always comes from Fly's proxy.
 * Global and first in the stack (bootstrap/app.php).
 */
class UseVerifiedClientAddress
{
    public function handle(Request $request, Closure $next): Response
    {
        $address = ClientIp::of($request);

        if ($address !== '') {
            $request->server->set('REMOTE_ADDR', $address);
        }

        return $next($request);
    }
}
