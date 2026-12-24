<?php

use App\Services\Terms;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Octane\Listeners\FlushAuthenticationState;
use Laravel\Octane\Listeners\FlushQueuedCookies;
use Laravel\Octane\Listeners\FlushSessionState;
use Laravel\Octane\Listeners\PrepareSocialiteForNextOperation;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as DiscordUser;

/*
| A visitor with nothing to remember gets no session (StartSessionWhenNeeded). Everything here uses the sessions
| table, as the live site does, and sends each request the way a browser does: with the cookies it holds and no
| other trace of the request before.
*/

/**
 * One request of a browser that holds these cookies. Before it the server forgets the visitor before, as it does on
 * the live site: between two requests Octane clears the cookies in waiting, the session, who is signed in and the
 * sign-in with Discord. The test client would carry all of that over.
 *
 * @param  array<string, string>  $cookies
 * @param  array<string, mixed>  $data
 * @param  array<string, string>  $headers
 */
function browserSends(string $method, string $uri, array $cookies = [], array $data = [], array $headers = []): TestResponse
{
    foreach ([FlushQueuedCookies::class, FlushSessionState::class, FlushAuthenticationState::class, PrepareSocialiteForNextOperation::class] as $listener) {
        (new $listener)->handle((object) ['sandbox' => app()]);
    }

    $server = Arr::mapWithKeys($headers, fn (string $value, string $name): array => ['HTTP_'.strtoupper(str_replace('-', '_', $name)) => $value]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        return test()->call($method, $uri, $data, $cookies, [], $server);
    } finally {
        DB::disableQueryLog();
    }
}

/**
 * The cookies a browser holds after an answer: it keeps what it was given and drops what it was told to drop.
 *
 * @param  array<string, string>  $held
 * @return array<string, string>
 */
function cookiesAfter(TestResponse $answer, array $held = []): array
{
    foreach ($answer->headers->getCookies() as $cookie) {
        if ($cookie->isCleared()) {
            unset($held[$cookie->getName()]);
        } else {
            $held[$cookie->getName()] = (string) $cookie->getValue();
        }
    }

    return $held;
}

/**
 * What the last request did with the sessions table, as the first word of each statement.
 *
 * @return list<string>
 */
function sessionStatements(): array
{
    return collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $query): bool => str_contains($query, '"sessions"'))
        ->map(fn (string $query): string => strtolower(strtok($query, ' ')))
        ->values()->all();
}

/**
 * The cookies of a browser whose owner has just signed in with Discord.
 *
 * @return array<string, string>
 */
function signedInBrowser(): array
{
    Socialite::fake('discord', (new DiscordUser)->setRaw(['global_name' => 'Sample Vex'])->map(['id' => '200000000000000001', 'name' => 'sample.vex']));

    $cookies = cookiesAfter(browserSends('GET', '/sign-in/discord/callback?code=x')->assertRedirect(route('agree')));

    return cookiesAfter(browserSends('POST', '/agree', $cookies, ['version' => Terms::version()], ['Sec-Fetch-Site' => 'same-origin'])->assertRedirect(route('app')), $cookies);
}

/**
 * The check that a form was sent from this site lets everything through while tests run. Here it works as it does
 * on the live site.
 */
function checkFormsAsOnTheLiveSite(): void
{
    app()->bind(PreventRequestForgery::class, fn (Application $app): PreventRequestForgery => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
}

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('session.driver', 'database');
    // The lottery that deletes old sessions would add a statement to a request now and then.
    config()->set('session.lottery', [0, 100]);
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
});

it('sets no cookie for a visitor who is not signed in', function (string $page): void {
    expect(browserSends('GET', $page)->assertOk()->headers->getCookies())->toBe([]);
})->with(['/', '/kills', '/leaderboards', '/app', '/how-kills-count', '/legal', '/terms', '/sign-in']);

it('keeps somebody signed in when their session has run out', function (): void {
    $cookies = signedInBrowser();
    DB::table('sessions')->delete();
    unset($cookies[config('session.cookie')]);

    $answer = browserSends('GET', '/account', $cookies)->assertOk();

    // With a new session, which the next page finds.
    $cookies = cookiesAfter($answer, $cookies);
    expect($cookies)->toHaveKey(config('session.cookie'));
    browserSends('GET', '/account', $cookies)->assertOk();
    expect(DB::table('sessions')->count())->toBe(1);

    // Signing out ends it for good.
    $cookies = cookiesAfter(browserSends('POST', '/sign-out', $cookies)->assertRedirect(route('home')), $cookies);
    browserSends('GET', '/account', $cookies)->assertRedirect(route('sign-in'));
});

it('asks the sessions table nothing about a visitor who is not signed in', function (): void {
    browserSends('GET', '/leaderboards')->assertOk();

    expect(sessionStatements())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
});

it('leaves the worker as it was for the next visitor', function (): void {
    browserSends('GET', '/leaderboards')->assertOk();

    expect(session()->getHandler())->toBeInstanceOf(DatabaseSessionHandler::class)
        ->and(session()->all())->toBe([]);
});

it('signs in with Discord with nothing but the cookies of a browser', function (): void {
    config()->set('services.discord.guzzle', ['handler' => HandlerStack::create(new MockHandler([
        new Response(200, [], json_encode(['access_token' => 'made-up', 'token_type' => 'Bearer', 'expires_in' => 604800, 'scope' => 'identify'])),
        new Response(200, [], json_encode(['id' => '200000000000000001', 'username' => 'sample.vex', 'global_name' => 'Sample Vex', 'discriminator' => '0', 'avatar' => '0123abcd'])),
    ]))]);

    $cookies = cookiesAfter(browserSends('GET', '/account')->assertRedirect(route('sign-in')));

    expect(array_keys($cookies))->toEqualCanonicalizing([config('session.cookie'), 'XSRF-TOKEN'])
        ->and(sessionStatements())->toBe(['select', 'insert']);

    $toDiscord = browserSends('GET', '/sign-in/discord', $cookies)->assertRedirect();
    $cookies = cookiesAfter($toDiscord, $cookies);
    parse_str((string) parse_url($toDiscord->headers->get('Location'), PHP_URL_QUERY), $query);

    $back = browserSends('GET', '/sign-in/discord/callback?code=x&state='.$query['state'], $cookies)->assertRedirect(route('agree'));
    $cookies = cookiesAfter($back, $cookies);

    // The question about the terms of use, and back to the page that asked for the sign-in.
    $cookies = cookiesAfter(browserSends('GET', '/agree', $cookies)->assertOk(), $cookies);
    $agreed = browserSends('POST', '/agree', $cookies, ['version' => Terms::version()])->assertRedirect(route('account'));
    $cookies = cookiesAfter($agreed, $cookies);

    browserSends('GET', '/account', $cookies)->assertOk()->assertInertia(fn (Page $page) => $page->where('auth.name', 'Sample Vex'));

    expect(DB::table('sessions')->whereNotNull('user_id')->count())->toBe(1);
});

it('keeps the session of somebody who is signed in', function (): void {
    $cookies = signedInBrowser();
    $stored = DB::table('sessions')->whereNotNull('user_id')->sole();

    $answer = browserSends('GET', '/leaderboards', $cookies)->assertOk()->assertInertia(fn (Page $page) => $page->where('auth.name', 'Sample Vex'));

    expect($answer->getCookie(config('session.cookie'))->getValue())->toBe($stored->id)
        ->and($answer->getCookie('XSRF-TOKEN', false)->isCleared())->toBeFalse()
        ->and(sessionStatements())->toBe(['select', 'update'])
        ->and(DB::table('sessions')->pluck('id')->all())->toBe([$stored->id]);
});

it('leaves nothing behind when somebody signs out', function (): void {
    $cookies = signedInBrowser();

    $answer = browserSends('POST', '/sign-out', $cookies)->assertRedirect(route('home'));

    expect(cookiesAfter($answer, $cookies))->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
});

it('shows a message on the next page and lets the session go after that', function (): void {
    $cookies = cookiesAfter(browserSends('GET', '/sign-in/discord/callback?error=access_denied')->assertRedirect(route('sign-in')));

    expect(DB::table('sessions')->count())->toBe(1);

    $shown = browserSends('GET', '/sign-in', $cookies)->assertInertia(fn (Page $page) => $page->where('flash.error', 'sign_in.cancelled'));
    $cookies = cookiesAfter($shown, $cookies);

    $after = browserSends('GET', '/sign-in', $cookies)->assertInertia(fn (Page $page) => $page->where('flash.error', null));

    expect(cookiesAfter($after, $cookies))->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);

    browserSends('GET', '/sign-in')->assertOk();

    expect(sessionStatements())->toBe([]);
});

it('takes the cookies back when their session no longer exists', function (): void {
    $cookies = cookiesAfter(browserSends('GET', '/account')->assertRedirect(route('sign-in')));
    DB::table('sessions')->delete();

    $answer = browserSends('GET', '/leaderboards', $cookies)->assertOk();

    expect(array_keys($cookies))->toEqualCanonicalizing([config('session.cookie'), 'XSRF-TOKEN'])
        ->and(cookiesAfter($answer, $cookies))->toBe([])
        ->and(sessionStatements())->toBe(['select', 'delete'])
        ->and(DB::table('sessions')->count())->toBe(0);
});

it('takes a cookie back that it cannot read, without asking the sessions table', function (): void {
    $answer = browserSends('GET', '/leaderboards', [config('session.cookie') => 'made-up'])->assertOk();

    expect(cookiesAfter($answer, [config('session.cookie') => 'made-up']))->toBe([])
        ->and(sessionStatements())->toBe([]);
});

/*
| The choice of language is the one form a visitor without a session can send. It is sent the way the footer sends
| it (SiteFooter.vue): through Inertia, with the address of the page it is on.
*/
it('lets a visitor without a session choose a language at the first try', function (array $saysWhereFrom): void {
    checkFormsAsOnTheLiveSite();

    $answer = browserSends('POST', '/preferences', [], ['locale' => 'de', 'from' => '/leaderboards'], [...$saysWhereFrom, 'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->assertRedirect('/leaderboards');
    $cookies = cookiesAfter($answer);

    expect($cookies)->toBe(['locale' => 'de'])
        ->and(sessionStatements())->toBe([]);

    $reloaded = browserSends('GET', '/leaderboards', $cookies)->assertInertia(fn (Page $page) => $page->where('locale', 'de')->where('flash.error', null));

    expect(cookiesAfter($reloaded, $cookies))->toBe(['locale' => 'de'])
        ->and(DB::table('sessions')->count())->toBe(0);
})->with([
    'a browser of today' => [['Sec-Fetch-Site' => 'same-origin']],
    'a browser that does not say where a form comes from' => [[]],
]);

it('refuses a choice of language that another site sends, and starts no session for it', function (array $saysWhereFrom): void {
    checkFormsAsOnTheLiveSite();

    $answer = browserSends('POST', '/preferences', [], ['locale' => 'de', 'from' => '/leaderboards'], $saysWhereFrom)->assertForbidden();

    expect($answer->headers->getCookies())->toBe([])
        ->and(sessionStatements())->toBe([]);
})->with([
    'a browser of today' => [['Sec-Fetch-Site' => 'cross-site', 'Referer' => 'https://other.example/page']],
    'a browser that does not say where a form comes from' => [['Referer' => 'https://other.example/page']],
]);

it('does not let a form on another site sign somebody out', function (): void {
    checkFormsAsOnTheLiveSite();
    $cookies = signedInBrowser();

    // The browser keeps the cookies of this site to itself when another site sends the form.
    $answer = browserSends('POST', '/sign-out', [], [], ['Sec-Fetch-Site' => 'cross-site', 'Referer' => 'https://other.example/page'])
        ->assertRedirect(route('home'));

    expect($answer->headers->getCookies())->toBe([])
        ->and(sessionStatements())->toBe([]);

    browserSends('GET', '/account', $cookies)->assertOk()->assertInertia(fn (Page $page) => $page->where('auth.name', 'Sample Vex')->where('flash.error', null));

    expect(DB::table('sessions')->count())->toBe(1);
});

it('asks a browser that does not say where a form comes from to try again when its session has run out', function (): void {
    checkFormsAsOnTheLiveSite();

    $cookies = cookiesAfter(browserSends('POST', '/sign-out', [], [], ['Referer' => url('/leaderboards')])->assertRedirect('/leaderboards'));

    expect(DB::table('sessions')->count())->toBe(1);

    $asked = browserSends('GET', '/leaderboards', $cookies)->assertInertia(fn (Page $page) => $page->where('flash.error', 'session_expired'));
    $cookies = cookiesAfter($asked, $cookies);

    $after = browserSends('GET', '/leaderboards', $cookies)->assertInertia(fn (Page $page) => $page->where('flash.error', null));

    expect(cookiesAfter($after, $cookies))->toBe([])
        ->and(DB::table('sessions')->count())->toBe(0);
});

it('deletes old sessions only on requests that use the sessions table', function (): void {
    config()->set('session.lottery', [1, 1]);
    DB::table('sessions')->insert(['id' => str_repeat('a', 40), 'payload' => '', 'last_activity' => now()->subDay()->getTimestamp()]);

    browserSends('GET', '/leaderboards')->assertOk();

    expect(sessionStatements())->toBe([])
        ->and(DB::table('sessions')->count())->toBe(1);

    browserSends('GET', '/account')->assertRedirect(route('sign-in'));

    expect(DB::table('sessions')->where('id', str_repeat('a', 40))->exists())->toBeFalse()
        ->and(DB::table('sessions')->count())->toBe(1);
});
