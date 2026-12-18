<?php

use App\Models\Kill;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Board;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;

/*
| These tests turn server-side rendering on, but every request to the SSR server is faked.
*/

beforeEach(function () {
    $this->withoutVite();
    config(['inertia.ssr.enabled' => true, 'inertia.ssr.ensure_bundle_exists' => false]);
});

function ssrIsPaused(): bool
{
    return Cache::store(config('killboard.cache_store'))->has(AppServiceProvider::SSR_PAUSED);
}

it('uses the markup of the SSR server when it answers', function () {
    Http::fake(['*/render' => Http::response(['head' => [], 'body' => '<div id="app">RENDERED BY THE SSR SERVER</div>'])]);

    $this->get('/legal')->assertOk()->assertSee('RENDERED BY THE SSR SERVER');
});

it('goes on asking an SSR server that is merely down, and logs it once', function () {
    $calls = 0;
    Http::fake(function () use (&$calls): never {
        $calls++;

        throw new ConnectionException('Connection refused');
    });
    Log::spy();

    $this->get('/legal')->assertOk()->assertSee('data-page="app"', false);
    $this->get('/legal')->assertOk();

    expect(ssrIsPaused())->toBeFalse()->and($calls)->toBe(2);
    Log::shouldHaveReceived('warning')->once();
});

it('leaves a stalled SSR server alone for half a minute', function () {
    $calls = 0;
    Http::fake(function () use (&$calls): never {
        $calls++;
        test()->travel(2)->seconds();

        throw new ConnectionException('Operation timed out');
    });

    $this->get('/legal')->assertOk();
    expect(ssrIsPaused())->toBeTrue();

    $this->get('/legal')->assertOk();
    expect($calls)->toBe(1);

    $this->travel(AppServiceProvider::SSR_PAUSE_SECONDS + 1)->seconds();
    $this->get('/legal')->assertOk();
    expect($calls)->toBe(2);
});

it('does not pause for an error the SSR server reports itself', function () {
    Http::fake(function () {
        test()->travel(2)->seconds();

        return Http::response(['error' => 'window is not defined', 'type' => 'browser-api'], 500);
    });

    $this->get('/legal')->assertOk();

    expect(ssrIsPaused())->toBeFalse();
});

it('keeps the switch in the configuration working', function () {
    Http::fake();
    config(['inertia.ssr.enabled' => false]);

    $this->get('/legal')->assertOk();

    Http::assertNothingSent();
});

it('refuses to load relations one row at a time outside production', function () {
    Kill::factory()->count(2)->create();

    expect(fn () => Kill::query()->get()->first()->ship)->toThrow(LazyLoadingViolationException::class);
});

it('gives an error page its texts even when the request never reached the page', function (string $url) {
    config(['inertia.ssr.enabled' => false]);

    $this->withUnencryptedCookie('locale', 'de')->get($url)->assertNotFound()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('ErrorPage', false)
        ->where('status', 404)
        ->where('locale', 'de')
        ->where('auth', null)
        ->where('messages', fn ($messages) => ($messages['error.404_title'] ?? null) === trans('site', locale: 'de')['error.404_title']));
})->with(['/no-such-page', '/kills/1']);

/**
 * An SSR server that says how often it was asked and which kill is the newest.
 */
function countingRenderer(int &$calls): void
{
    Http::fake(function (Request $request) use (&$calls) {
        $calls++;

        return Http::response(['head' => ['<title>T</title>'], 'body' => "<div>RENDERING {$calls}, KILL {$request['props']['latestId']}</div>"]);
    });
}

it('renders the front page once for everybody who is signed out', function () {
    $calls = 0;
    countingRenderer($calls);

    $this->get('/')->assertSee('RENDERING 1')->assertSee('<title>T</title>', false);
    $this->get('/')->assertSee('RENDERING 1')->assertSee('<title>T</title>', false);
    $this->get('/?from=somewhere')->assertSee('RENDERING 2');
    $this->withUnencryptedCookie('locale', 'de')->get('/')->assertSee('RENDERING 3');
    $this->withUnencryptedCookie('locale', 'en')->get('/')->assertSee('RENDERING 1');

    $this->travel(61)->seconds();
    $this->get('/')->assertSee('RENDERING 4');
    $this->actingAs(User::factory()->create())->get('/')->assertSee('RENDERING 5');
});

it('renders the front page again as soon as there is a new kill', function () {
    $calls = 0;
    countingRenderer($calls);
    $this->get('/')->assertSee('KILL 0');

    $kill = Kill::factory()->create();
    app(Board::class)->refresh();

    $this->get('/')->assertSee("KILL {$kill->id}");
});

it('does not keep a rendering that failed', function () {
    Http::fake(['*/render' => Http::sequence()->push(['error' => 'broken', 'type' => 'render'], 500)->push(['head' => [], 'body' => '<div>RENDERED</div>'])]);

    $this->get('/')->assertOk()->assertDontSee('RENDERED');
    $this->get('/')->assertSee('RENDERED');
});
