<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Board;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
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
        ->where('again', null)
        ->where('messages', fn ($messages) => ($messages['error.404_title'] ?? null) === trans('site', locale: 'de')['error.404_title']));
})->with(['/no-such-page', '/kills/1']);

it('sends nobody to another site to try again', function () {
    config(['inertia.ssr.enabled' => false, 'app.debug' => false]);
    Route::fallback(fn () => abort(503))->middleware('web');
    $request = HttpRequest::create('/');
    $request->server->set('REQUEST_URI', '//example.com/made-up-error');

    TestResponse::fromBaseResponse($this->app->make(Kernel::class)->handle($request))->assertStatus(503)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('again', '/example.com/made-up-error'));
});

it('says where to try again only when that can help', function (int $status, ?string $again) {
    config(['inertia.ssr.enabled' => false, 'app.debug' => false]);
    Route::middleware('web')->any('/made-up-error', fn () => abort($status));

    $this->get('/made-up-error?period=all&show=kills')->assertStatus($status)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('ErrorPage', false)->where('status', $status)->where('again', $again));
    // What was sent with a form can't be sent again with a link.
    $this->post('/made-up-error')->assertStatus($status)->assertInertia(fn (AssertableInertia $page) => $page->where('again', null));
})->with([
    [500, '/made-up-error?period=all&show=kills'],
    [503, '/made-up-error?period=all&show=kills'],
    [404, null],
    [403, null],
]);

it('has the browser encrypt the pages in its history', function () {
    config(['inertia.ssr.enabled' => false]);

    $this->get('/legal', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->assertOk()->assertJsonPath('encryptHistory', true)->assertJsonMissingPath('clearHistory');

    expect(file_get_contents(base_path('fly.toml')))->toContain("INERTIA_ENCRYPT_HISTORY = 'true'");
});

/**
 * An SSR server that says how often it was asked and which kill is the newest.
 */
function countingRenderer(int &$calls): void
{
    Http::fake(function (Request $request) use (&$calls) {
        $calls++;

        return Http::response(['head' => ['<title>T</title>'], 'body' => "<div>RENDERING {$calls}, KILL ".($request['props']['latest']['id'] ?? 0).'</div>']);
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

/**
 * An SSR server that says how often it was asked and whose page it rendered: a pilot's, a place's or a star system's.
 */
function namingRenderer(int &$calls): void
{
    Http::fake(function (Request $request) use (&$calls) {
        $calls++;
        $props = $request['props'];
        $name = $props['pilot']['name'] ?? $props['place']['name'] ?? $props['system']['name'];

        return Http::response(['head' => [], 'body' => "<div>RENDERING {$calls} OF {$name}</div>"]);
    });
}

it('renders the page of every pilot, star system and place once for everybody who is signed out', function () {
    $calls = 0;
    namingRenderer($calls);
    $vex = Player::factory()->create(['name' => 'Sample_Vex']);
    $maru = Player::factory()->create(['name' => 'Test-Maru']);
    Kill::factory()->create(['killer_id' => $vex->id, 'victim_id' => $maru->id]);
    $pages = [
        '/players/Sample_Vex' => 'RENDERING 1 OF Sample_Vex',
        '/players/Test-Maru' => 'RENDERING 2 OF Test-Maru',
        '/systems/Stanton' => 'RENDERING 3 OF Stanton',
        '/systems/Stanton/Daymar' => 'RENDERING 4 OF Daymar',
    ];

    // Twice: nobody gets the page of another pilot or place, and none pushes another out.
    foreach ([...array_keys($pages), ...array_keys($pages)] as $url) {
        $this->get($url)->assertSee($pages[$url]);
    }

    $this->get('/players/Sample_Vex?show=kills')->assertSee('RENDERING 5 OF Sample_Vex');
    $this->get('/players/Sample_Vex?show=kills')->assertSee('RENDERING 6 OF Sample_Vex');
    $this->withUnencryptedCookie('locale', 'de')->get('/players/Sample_Vex')->assertSee('RENDERING 7 OF Sample_Vex');
    $this->withUnencryptedCookie('locale', 'en')->get('/players/Sample_Vex')->assertSee('RENDERING 1 OF Sample_Vex');

    $this->travel(61)->seconds();
    $this->get('/players/Sample_Vex')->assertSee('RENDERING 8 OF Sample_Vex');
});

it('renders the page of a pilot again as soon as one of their kills is new', function () {
    $calls = 0;
    namingRenderer($calls);
    $pilot = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['killer_id' => $pilot->id]);
    $this->get('/players/Sample_Vex')->assertSee('RENDERING 1 OF Sample_Vex');

    app(Board::class)->refresh([Kill::factory()->create(['killer_id' => $pilot->id, 'destroyed_at' => now()])]);

    $this->get('/players/Sample_Vex')->assertSee('RENDERING 2 OF Sample_Vex');
});

it('keeps no rendering for somebody who is signed in, and gives them none', function () {
    $calls = 0;
    namingRenderer($calls);
    Kill::factory()->create(['killer_id' => Player::factory()->create(['name' => 'Sample_Vex'])->id]);
    $this->get('/players/Sample_Vex')->assertSee('RENDERING 1 OF Sample_Vex');

    $this->actingAs(User::factory()->create());
    $this->get('/players/Sample_Vex')->assertSee('RENDERING 2 OF Sample_Vex');
    $this->get('/players/Sample_Vex')->assertSee('RENDERING 3 OF Sample_Vex');

    app('auth')->forgetGuards();
    $this->get('/players/Sample_Vex')->assertSee('RENDERING 1 OF Sample_Vex');
});
