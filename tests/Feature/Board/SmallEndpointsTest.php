<?php

use App\Http\Middleware\SetLocale;
use App\Jobs\RefreshServerStatus;
use App\Models\Kill;
use App\Services\Rsi\Pace;
use App\Services\ServerStatus;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('tells open pages without a session which version of the board is the latest', function () {
    $this->withoutVite();
    Kill::factory()->create();

    $response = $this->get('/live')->assertOk()->assertExactJson(['version' => $this->get('/kills')->inertiaProps('boardVersion')]);

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=5')
        ->and($response->headers->getCookies())->toBe([]);
});

it('answers the health checks with one word', function () {
    $this->get('/up')->assertOk()->assertContent('ok')->assertHeader('Content-Type', 'text/plain; charset=utf-8');
    $this->get('/up/db')->assertOk()->assertContent('ok');
});

it('reports a broken database without details', function () {
    DB::shouldReceive('select')->andThrow(new RuntimeException('password for user "example" failed'));

    $this->get('/up/db')->assertServiceUnavailable()->assertContent('unavailable');
});

it('asks the rendering server how it is', function () {
    Http::fakeSequence('127.0.0.1:13714/health')->push(['status' => 'OK'])->push('', 500)->pushFailedConnection();

    $this->get('/up/ssr')->assertOk()->assertContent('ok');
    $this->get('/up/ssr')->assertServiceUnavailable()->assertContent('unavailable');
    $this->get('/up/ssr')->assertServiceUnavailable()->assertContent('unavailable');
});

/*
| The choice of language arrives the way the footer sends it: through Inertia, which marks its requests with a
| header. Without that header it is refused (PreferencesRequest).
*/
it('remembers the language for a year', function () {
    $response = $this->from('/leaderboards')->withHeader('X-Inertia', 'true')->post('/preferences', ['locale' => 'zh-CN'])
        ->assertRedirect('/leaderboards')
        ->assertPlainCookie(SetLocale::COOKIE, 'zh-CN');

    expect($response->getCookie(SetLocale::COOKIE, false)->getExpiresTime())->toBeGreaterThan(now()->addDays(364)->getTimestamp());
});

it('refuses an unknown language', function (mixed $locale) {
    $this->withHeader('X-Inertia', 'true')->post('/preferences', ['locale' => $locale])->assertSessionHasErrors('locale')->assertCookieMissing(SetLocale::COOKIE);
})->with(['xx', '../en', [['en']], null]);

it('returns to the page the language was chosen on, also when the browser does not say where it comes from', function () {
    $this->withHeader('X-Inertia', 'true')->post('/preferences', ['locale' => 'de', 'from' => '/kills?page=2'])
        ->assertRedirect('/kills?page=2')
        ->assertPlainCookie(SetLocale::COOKIE, 'de');
});

it('sends nobody to another site after the choice of language', function (mixed $from) {
    $this->withHeader('X-Inertia', 'true')->post('/preferences', ['locale' => 'de', 'from' => $from])
        ->assertRedirect('/')
        ->assertPlainCookie(SetLocale::COOKIE, 'de');
})->with(['//other.example/page', 'https://other.example/page', '/\\other.example/page', "/kills\nLocation: https://other.example", [['/kills']], 'kills']);

it('says how the game servers are', function (mixed $answer, string $expected) {
    Http::fake(['status.robertsspaceindustries.com/*' => Http::response($answer)]);

    RefreshServerStatus::dispatchSync();

    expect(app(ServerStatus::class)->current())->toBe($expected);
})->with([
    'up' => [['systems' => [['name' => 'Platform', 'status' => 'outage'], ['name' => 'Persistent Universe', 'status' => 'operational']]], 'operational'],
    'degraded' => [['systems' => [['name' => 'Persistent Universe', 'status' => 'degraded']]], 'degraded'],
    'maintenance' => [['systems' => [['name' => 'Persistent Universe', 'status' => 'maintenance']]], 'maintenance'],
    'down' => [['systems' => [['name' => 'Persistent Universe', 'status' => 'outage']]], 'outage'],
    'new word' => [['systems' => [['name' => 'Persistent Universe', 'status' => '<b>odd</b>']]], 'unknown'],
    'missing system' => [['systems' => []], 'unknown'],
    'other format' => ['<html></html>', 'unknown'],
]);

it('keeps the last known status for a while when the status page is down', function () {
    Http::fakeSequence('status.robertsspaceindustries.com/*')
        ->push(['systems' => [['name' => 'Persistent Universe', 'status' => 'operational']]])
        ->push('', 500);

    app(ServerStatus::class)->refresh();
    $this->travel(5)->minutes();
    expect(fn () => app(ServerStatus::class)->refresh())->toThrow(RequestException::class)
        ->and(app(ServerStatus::class)->current())->toBe('operational');

    $this->travel(20)->minutes();
    expect(app(ServerStatus::class)->current())->toBe('unknown');
});

it('leaves the status page alone during a break RSI asked for', function () {
    Http::fake(['status.robertsspaceindustries.com/*' => Http::response(['systems' => [['name' => 'Persistent Universe', 'status' => 'operational']]])]);
    app(Pace::class)->pause();

    RefreshServerStatus::dispatchSync();

    Http::assertNothingSent();

    $this->travel(16)->minutes();
    RefreshServerStatus::dispatchSync();

    expect(app(ServerStatus::class)->current())->toBe('operational');
});

it('never asks the status page while a visitor waits', function () {
    Http::fake();

    expect(app(ServerStatus::class)->current())->toBe('unknown');
    Http::assertNothingSent();
});
