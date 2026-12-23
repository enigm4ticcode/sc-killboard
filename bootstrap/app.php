<?php

use App\Http\Controllers\FeedbackController;
use App\Http\Middleware\AsksForAgreement;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NotWhileBanned;
use App\Http\Middleware\OnlyAdmins;
use App\Http\Middleware\RedirectToOwnAddress;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\StartSessionWhenNeeded;
use App\Http\Middleware\UseVerifiedClientAddress;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Support\Header;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/app-api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/app/v1',
        then: function (): void {
            // Pages of the machine itself and small public answers: no session, no cookies, no Inertia.
            Route::group([], __DIR__.'/../routes/stateless.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([SecurityHeaders::class, UseVerifiedClientAddress::class]);

        // Only the scheme is taken from the proxy; the address comes from UseVerifiedClientAddress.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_PROTO);

        // For every request, so error pages of unknown addresses and during a database outage have a language too.
        $middleware->append(SetLocale::class);
        $middleware->web(append: [HandleInertiaRequests::class, AsksForAgreement::class], prepend: [RedirectToOwnAddress::class]);

        // A visitor with nothing to remember gets no session: no statement in the sessions table and no cookie.
        $middleware->web(replace: [StartSession::class => StartSessionWhenNeeded::class]);

        $middleware->encryptCookies(except: [SetLocale::COOKIE]);

        // The choice of language has no session to keep a form token in. PreferencesRequest checks who sends it.
        $middleware->preventRequestForgery(except: ['preferences']);

        // What a token of the Windows app may do (routes/app-api.php), and who runs the site (routes/web.php).
        $middleware->alias(['ability' => CheckForAnyAbility::class, 'admin' => OnlyAdmins::class, 'not-banned' => NotWhileBanned::class]);

        // Somebody whose session ended while they wrote a feedback goes back to the form, which has kept the text and
        // says what to do.
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->routeIs('feedback.store')
            ? FeedbackController::form($request->input('page'))
            : route('sign-in'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The usual message holds the values too, and those can be names and tokens.
        $exceptions->report(function (QueryException $exception): bool {
            Log::error('The database refused a query', [
                'state' => $exception->getCode(),
                'query' => $exception->getSql(),
                'url' => request()->path(),
            ]);

            return false;
        });

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if ($request->is('api/*') || $request->expectsJson() && ! $request->inertia()) {
                return $response;
            }

            $status = $response->getStatusCode();

            if ($status === 419) {
                // A form that the browser itself says another site sent gets no message. The message would start a
                // session, and its cookie would take the place of the visitor's own and sign them out.
                return in_array($request->header('Sec-Fetch-Site'), [null, 'same-origin'], true)
                    ? back()->with('error', 'session_expired')
                    : to_route('home');
            }

            // Refusing has to cost less than answering, or the rate limit protects nothing. So a refused page load
            // keeps the small page Laravel has made of errors/429.blade.php, which needs no SSR server and no script.
            // A page that is already open asks through Inertia and can only show Inertia's answer.
            // The address then has two answers, and the rate limiter refuses before HandleInertiaRequests can say so.
            // Without this header a browser that goes back in its history takes Inertia's answer out of its cache and
            // shows it as the page: raw JSON.
            if ($status === 429 && ! $request->inertia()) {
                return $response->setVary(Header::INERTIA, false);
            }

            if (in_array($status, [403, 404, 429], true) || (! config('app.debug') && in_array($status, [500, 503], true))) {
                $shared = Inertia::getShared('messages') === null ? HandleInertiaRequests::shareForErrorPage() : [];
                $page = Inertia::render('ErrorPage', [
                    ...$shared,
                    'status' => $status,
                    // Where "try again" leads. Only what was asked for with GET can be asked for again with a link.
                    // With two slashes in front it would be the address of another site.
                    'again' => $request->isMethod('GET') && in_array($status, [429, 500, 503], true) ? '/'.ltrim($request->getRequestUri(), '/') : null,
                ])->toResponse($request)->setStatusCode($status);

                // How long to wait, as the rate limiter said it.
                if ($status === 429 && $exception instanceof HttpExceptionInterface) {
                    $page->headers->add($exception->getHeaders());
                }

                // The other of the two answers to a refused request, see above.
                if ($status === 429) {
                    $page->setVary(Header::INERTIA, false);
                }

                return $page;
            }

            return $response;
        });
    })->create();
