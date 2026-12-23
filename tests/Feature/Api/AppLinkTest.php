<?php

use App\Models\AppLink;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @return array<string, mixed> the answer the app gets
 */
function startLink(string $device = 'Test-PC'): array
{
    return test()->postJson('/api/app/v1/links', ['device_name' => $device, 'app_version' => '1.0.0', 'public_key' => base64_encode(random_bytes(32))])
        ->assertCreated()
        ->json();
}

it('starts a link with a short code for the person and a secret one for the app', function (): void {
    $answer = startLink();

    expect($answer['device_code'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($answer['user_code'])->toMatch('/^[BCDFGHJKLMNPQRSTVWXZ]{3}-[2-9]{4}$/')
        ->and($answer['connect_url'])->toBe(route('connect', ['code' => $answer['user_code']]))
        ->and($answer['interval'])->toBe(3)
        ->and($answer['expires_in'])->toBe(900);

    $link = AppLink::query()->sole();

    expect($link->device_code_hash)->toBe(hash('sha256', $answer['device_code']))
        ->and($link->getAttributes())->not->toContain($answer['device_code'])
        ->and($link->device_name)->toBe('Test-PC')
        ->and($link->user_id)->toBeNull()
        ->and($link->approved_at)->toBeNull();
});

it('refuses a link request it cannot read', function (array $body, string $field): void {
    $this->postJson('/api/app/v1/links', [...['device_name' => 'Test-PC', 'app_version' => '1.0.0', 'public_key' => base64_encode(random_bytes(32))], ...$body])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(AppLink::query()->count())->toBe(0);
})->with([
    'no name' => [['device_name' => ''], 'device_name'],
    'a name that is no text' => [['device_name' => ['Test-PC']], 'device_name'],
    'no version' => [['app_version' => null], 'app_version'],
    'strange version' => [['app_version' => 'latest'], 'app_version'],
]);

it('does not connect an app too old to report kills', function (): void {
    config()->set('killboard.app', [...config('killboard.app'), 'minimum_version' => '1.2.0', 'version' => '1.3.0', 'download_url' => 'https://example.com/app.exe']);

    $this->postJson('/api/app/v1/links', ['device_name' => 'Test-PC', 'app_version' => '1.1.9'])
        ->assertStatus(426)
        ->assertJson(['error' => 'update_required', 'latest' => ['version' => '1.3.0', 'url' => 'https://example.com/app.exe']]);

    expect(AppLink::query()->count())->toBe(0);
});

it('accepts a PC with any name and shows what can be seen of it', function (string $name, string $shown): void {
    $this->postJson('/api/app/v1/links', ['device_name' => $name, 'app_version' => '1.0.0', 'public_key' => base64_encode(random_bytes(32))])->assertCreated();

    expect(AppLink::query()->sole()->device_name)->toBe($shown);
})->with([
    'a long name' => [str_repeat('x', 65), str_repeat('x', 64)],
    'control characters' => ["Test\u{0000}-PC", 'Test-PC'],
    'text that runs backwards' => ["Test\u{202E}-PC\u{200B}", 'Test-PC'],
]);

it('clears expired links when a new one starts', function (): void {
    startLink('Old-PC');
    $this->travel(16)->minutes();
    startLink('New-PC');

    expect(AppLink::query()->pluck('device_name')->all())->toBe(['New-PC']);
});

it('lets the app wait until somebody approves', function (): void {
    $deviceCode = startLink()['device_code'];

    $this->postJson('/api/app/v1/links/token', ['device_code' => $deviceCode])
        ->assertStatus(202)
        ->assertExactJson(['status' => 'waiting']);
});

it('hands out the token exactly once', function (): void {
    $user = User::factory()->create(['name' => 'Sample Person']);
    $deviceCode = startLink()['device_code'];
    AppLink::query()->sole()->update(['user_id' => $user->id, 'approved_at' => now()]);

    $answer = $this->postJson('/api/app/v1/links/token', ['device_code' => $deviceCode])
        ->assertOk()
        ->assertJson(['status' => 'connected', 'account' => ['name' => 'Sample Person']])
        ->json();

    $token = PersonalAccessToken::query()->sole();

    expect($token->name)->toBe('Test-PC')
        ->and($token->abilities)->toBe(['report-kills'])
        ->and($token->expires_at)->toBeNull()
        ->and($token->tokenable->is($user))->toBeTrue()
        ->and(AppLink::query()->count())->toBe(0);

    // The site knows the token, and wants the signature of the PC as well (SignedRequestTest).
    $this->withToken($answer['token'])->getJson('/api/app/v1/session')->assertUnauthorized()->assertJson(['error' => 'not_signed']);

    $this->postJson('/api/app/v1/links/token', ['device_code' => $deviceCode])
        ->assertGone()
        ->assertExactJson(['status' => 'expired']);

    expect(PersonalAccessToken::query()->count())->toBe(1);
});

it('says so when a link is over', function (bool $approved): void {
    $deviceCode = startLink()['device_code'];

    if ($approved) {
        AppLink::query()->sole()->update(['user_id' => User::factory()->create()->id, 'approved_at' => now()]);
    }

    $this->travel(16)->minutes();

    $this->postJson('/api/app/v1/links/token', ['device_code' => $deviceCode])->assertGone();

    expect(PersonalAccessToken::query()->count())->toBe(0);
})->with(['never approved' => false, 'approved but not collected' => true]);

it('does not know other device codes', function (): void {
    startLink();

    $this->postJson('/api/app/v1/links/token', ['device_code' => str_repeat('a', 64)])->assertGone();
    $this->postJson('/api/app/v1/links/token', ['device_code' => 'KRT-4827'])->assertUnprocessable();
});

it('slows down whoever starts links all the time', function (): void {
    foreach (range(1, 10) as $ignored) {
        startLink();
    }

    $this->postJson('/api/app/v1/links', ['device_name' => 'Test-PC', 'app_version' => '1.0.0', 'public_key' => base64_encode(random_bytes(32))])
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
});

it('protects everything but connecting and the newest version', function (): void {
    $open = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/') && ! in_array('auth:sanctum', $route->gatherMiddleware(), true))
        ->map(fn ($route): string => $route->uri())
        ->values()
        ->all();

    expect($open)->toBe(['api/app/v1/release', 'api/app/v1/links', 'api/app/v1/links/token']);
});
