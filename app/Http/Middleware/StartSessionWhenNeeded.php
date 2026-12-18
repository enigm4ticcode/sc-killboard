<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The framework's session middleware, with one difference: a visitor with nothing to remember gets no session. No
 * statement runs against the sessions table for them and no cookie is set, and that is nearly every visitor and
 * every bot. A session begins with the first thing worth remembering: a sign-in that is under way, who is signed
 * in, a message for the next page, the page to return to. From then on everything is as the framework does it.
 *
 * Without a session there is no form token. The only form such a visitor can send is the choice of language, and
 * the browser says "Sec-Fetch-Site: same-origin" about it, which the framework accepts in place of a token. A
 * browser too old to say so is asked to try again, and the message that asks brings a session and a token with it.
 *
 * Takes the place of StartSession in the "web" group (bootstrap/app.php, AppServiceProvider). Octane answers many
 * requests with one object of this class, so it keeps nothing about a request.
 */
class StartSessionWhenNeeded extends StartSession
{
    /** What the framework itself keeps in every session: the form token, the page before, and which messages are due. */
    private const array OWN_KEYS = ['_token', '_previous', '_flash'];

    /** The cookie with the form token, which the framework's forgery check adds to every answer. */
    private const string TOKEN_COOKIE = 'XSRF-TOKEN';

    /**
     * @param  Store  $session
     * @param  Closure(Request): (Response)  $next
     */
    protected function handleStatefulRequest(Request $request, $session, Closure $next): Response
    {
        $storedId = $this->idFromCookie($request, $session);

        if ($storedId === null) {
            $this->startWithoutReading($request, $session);
        } else {
            $this->startSession($request, $session);
            $this->collectGarbage($session);
        }

        $request->setLaravelSession($session);

        $response = $next($request);

        if (! $this->isWorthKeeping($session)) {
            $this->endWithoutSession($request, $response, $session, $storedId);

            return $response;
        }

        // Old sessions get their chance to be deleted whenever the table is used, so also when a session begins.
        if ($storedId === null) {
            $this->collectGarbage($session);
        }

        // What the framework does at the end of every request.
        $this->storeCurrentUrl($request, $session);
        $this->addCookieToResponse($response, $session);
        $this->saveSession($request);

        return $response;
    }

    /**
     * The id from the session cookie, if the browser sent one that this site gave out. Without it nothing can be
     * stored for this visitor: the id they have for this request was made a moment ago.
     */
    private function idFromCookie(Request $request, Store $session): ?string
    {
        $id = $request->cookies->get($session->getName());

        return $session->isValidId($id) ? $id : null;
    }

    /**
     * Opens the session of a visitor who brought none without asking the store for it. The store is put back at
     * once, so whatever this request leaves worth remembering is written where it belongs.
     */
    private function startWithoutReading(Request $request, Store $session): void
    {
        $session->setRequestOnHandler($request);
        $session->setExists(false);

        $store = $session->getHandler();
        $session->setHandler(new NullSessionHandler);

        try {
            $session->start();
        } finally {
            $session->setHandler($store);
        }
    }

    /**
     * A message that this request has just shown still counts: the framework takes it out when it saves, and the
     * session ends with the request after that. The visitor who was asked to try again has the token for it then.
     */
    private function isWorthKeeping(Store $session): bool
    {
        return Arr::except($session->all(), self::OWN_KEYS) !== [];
    }

    /**
     * Ends a request that left nothing to remember: nothing is written, and the answer carries neither the session
     * cookie nor the token cookie. A browser that brought them (a session that ran out or was emptied, somebody who
     * just signed out) is told to drop them and what was stored for it is deleted, so it costs nothing from then on.
     */
    private function endWithoutSession(Request $request, Response $response, Store $session, ?string $storedId): void
    {
        $config = $this->manager->getSessionConfig();

        $response->headers->removeCookie(self::TOKEN_COOKIE, $config['path'], $config['domain']);

        if ($storedId !== null) {
            $session->getHandler()->destroy($storedId);
        }

        foreach ([$session->getName() => $config['http_only'] ?? true, self::TOKEN_COOKIE => false] as $name => $httpOnly) {
            if ($request->cookies->has($name)) {
                $response->headers->setCookie(new Cookie(
                    $name, null, 1, $config['path'], $config['domain'], $config['secure'], $httpOnly, false,
                    $config['same_site'] ?? null, $config['partitioned'] ?? false,
                ));
            }
        }

        $session->flush();
    }
}
