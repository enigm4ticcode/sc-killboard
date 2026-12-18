<?php

use App\Http\Middleware\VerifyAppSignature;
use App\Models\AppLink;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;

/*
| A PC makes a key pair when it is connected, and signs every request after that.
*/
beforeEach(function (): void {
    Queue::fake();
    $this->keys = sodium_crypto_sign_keypair();
    $this->user = User::factory()->create();
});

/**
 * Connects a PC the way the app does it, with the public half of its key, and returns the token.
 */
function connectPc(User $user, ?string $keys): string
{
    $publicKey = $keys === null ? [] : ['public_key' => base64_encode(sodium_crypto_sign_publickey($keys))];
    $link = test()->postJson('/api/app/v1/links', ['device_name' => 'Test-PC', 'app_version' => '1.0.0', ...$publicKey])->assertCreated()->json();
    AppLink::query()->sole()->update(['user_id' => $user->id, 'approved_at' => now()]);

    return test()->postJson('/api/app/v1/links/token', ['device_code' => $link['device_code']])->assertOk()->json('token');
}

/**
 * @param  string|null  $keys  the key pair that signs, or null for no signature at all
 * @param  string|null  $signedBody  what is signed, when that is not what is sent
 */
function sendAsApp(string $token, string $method, string $path, string $body, ?string $keys, ?string $signedBody = null): TestResponse
{
    app('auth')->forgetGuards();
    $signature = $keys === null ? [] : ['HTTP_'.str_replace('-', '_', strtoupper(VerifyAppSignature::HEADER)) => base64_encode(sodium_crypto_sign_detached(
        VerifyAppSignature::signedText($method, $path, $signedBody ?? $body), sodium_crypto_sign_secretkey($keys),
    ))];

    return test()->call($method, $path, server: [
        'HTTP_AUTHORIZATION' => "Bearer {$token}", 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', ...$signature,
    ], content: $body);
}

/**
 * One kill, as the app sends it.
 */
function killsBody(string $killer = 'Sample_Vex'): string
{
    return json_encode([
        'app_version' => '1.0.0',
        'environment' => 'LIVE',
        'pilot' => ['name' => 'Sample_Vex', 'game_id' => '100000000001'],
        'kills' => [[
            'key' => str_repeat('a', 64), 'destroyed_at' => now()->subMinute()->format('Y-m-d\TH:i:s.v\Z'), 'vehicle_id' => '900000000103',
            'vehicle_class' => 'RSI_Mantis', 'owner_id' => '100000000002', 'killer' => ['name' => $killer, 'game_id' => '100000000001'], 'reason' => 'Combat',
        ]],
    ]);
}

it('keeps the key of the PC with its token', function (): void {
    connectPc($this->user, $this->keys);

    expect(PersonalAccessToken::query()->sole()->public_key)->toBe(base64_encode(sodium_crypto_sign_publickey($this->keys)));
});

it('accepts what the connected PC signed', function (): void {
    $token = connectPc($this->user, $this->keys);

    sendAsApp($token, 'GET', '/api/app/v1/session', '', $this->keys)->assertOk()->assertJsonPath('account.name', $this->user->name);
    sendAsApp($token, 'POST', '/api/app/v1/kills', killsBody(), $this->keys)->assertOk()->assertJsonPath('results.0.status', 'recorded');
});

it('refuses a token without the signature of its PC', function (?string $keys, ?string $signedBody): void {
    $token = connectPc($this->user, $this->keys);

    sendAsApp($token, 'POST', '/api/app/v1/kills', killsBody(), $keys === 'own' ? $this->keys : $keys, $signedBody)
        ->assertUnauthorized()
        ->assertJsonPath('error', 'not_signed');

    $this->assertDatabaseCount('kills', 0);
})->with([
    'no signature' => [null, null],
    'the signature of another PC' => [fn (): string => sodium_crypto_sign_keypair(), null],
    'a body that was changed on the way' => ['own', fn (): string => killsBody('Another_Pilot')],
]);

it('refuses a signature that was made for another request', function (): void {
    $token = connectPc($this->user, $this->keys);
    $signature = base64_encode(sodium_crypto_sign_detached(
        VerifyAppSignature::signedText('GET', '/api/app/v1/session', ''), sodium_crypto_sign_secretkey($this->keys),
    ));

    $this->withToken($token)->withHeader(VerifyAppSignature::HEADER, $signature)->deleteJson('/api/app/v1/session')->assertUnauthorized();

    expect(PersonalAccessToken::query()->count())->toBe(1);
});

it('refuses a signature it cannot read', function (string $signature): void {
    $token = connectPc($this->user, $this->keys);

    $this->withToken($token)->withHeader(VerifyAppSignature::HEADER, $signature)->getJson('/api/app/v1/session')->assertUnauthorized();
})->with(['not base64' => ['***'], 'too short' => [base64_encode('short')]]);

it('lets a PC through that was connected before requests were signed', function (): void {
    $token = connectPc($this->user, null);

    expect(PersonalAccessToken::query()->sole()->public_key)->toBeNull();

    sendAsApp($token, 'GET', '/api/app/v1/session', '', null)->assertOk();
});

it('refuses a key it cannot read when a PC is connected', function (string $key): void {
    $this->postJson('/api/app/v1/links', ['device_name' => 'Test-PC', 'app_version' => '1.0.0', 'public_key' => $key])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('public_key');
})->with(['too short' => [base64_encode('short')], 'not base64' => [str_repeat('*', 43).'=']]);
