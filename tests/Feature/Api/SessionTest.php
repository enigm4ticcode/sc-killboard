<?php

use App\Enums\AuditAction;
use App\Http\Middleware\VerifyAppSignature;
use App\Models\AuditEntry;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use App\Services\Terms;
use Laravel\Sanctum\PersonalAccessToken;

it('tells the app about its account', function (): void {
    config()->set('killboard.app', [...config('killboard.app'), 'version' => '1.4.0', 'download_url' => 'https://example.com/app.exe', 'minimum_version' => '1.1.0']);

    $user = User::factory()->create(['name' => 'Sample Person']);
    Player::factory()->for($user)->create(['name' => 'Test-Maru']);
    Player::factory()->for($user)->verified()->create(['name' => 'Sample_Vex']);
    Player::factory()->create(['name' => 'Example_Orrin']);

    $this->withToken($user->createToken('Test-PC', ['report-kills'])->plainTextToken)
        ->getJson('/api/app/v1/session')
        ->assertOk()
        ->assertExactJson([
            'account' => ['name' => 'Sample Person'],
            'pilots' => [['name' => 'Sample_Vex', 'verified' => true], ['name' => 'Test-Maru', 'verified' => false]],
            'minimum_version' => '1.1.0',
            'latest' => ['version' => '1.4.0', 'url' => 'https://example.com/app.exe'],
            'kills_url' => route('account'),
            'ban' => null,
            'log_only' => true,
            'terms' => ['version' => Terms::version(), 'agreed' => true],
        ]);
});

it('leads to the kills of the one pilot somebody has', function (): void {
    $user = User::factory()->create();
    Player::factory()->for($user)->create(['name' => 'Sample_Vex']);

    $this->withToken($user->createToken('Test-PC', ['report-kills'])->plainTextToken)
        ->getJson('/api/app/v1/session')
        ->assertJsonPath('kills_url', route('players.show', 'Sample_Vex'));
});

it('lets the apps read telemetry only once the owner decides so', function (): void {
    config()->set('killboard.app.log_only', false);

    $this->withToken(User::factory()->create()->createToken('Test-PC', ['report-kills'])->plainTextToken)
        ->getJson('/api/app/v1/session')
        ->assertOk()
        ->assertJson(['log_only' => false]);
});

it('has no latest version before the first release', function (): void {
    config()->set('killboard.app.version', null);

    $this->withToken(User::factory()->create()->createToken('Test-PC', ['report-kills'])->plainTextToken)
        ->getJson('/api/app/v1/session')
        ->assertOk()
        ->assertJson(['pilots' => [], 'latest' => null]);
});

it('disconnects only the app that asks', function (): void {
    $user = User::factory()->create();
    $user->createToken('Other-PC', ['report-kills']);
    $token = $user->createToken('Test-PC', ['report-kills'])->plainTextToken;

    $this->withToken($token)->deleteJson('/api/app/v1/session')->assertNoContent();

    expect(PersonalAccessToken::query()->pluck('name')->all())->toBe(['Other-PC']);

    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/app/v1/session')->assertUnauthorized();
});

it('deletes the account of a child when the app asks', function (): void {
    $user = User::factory()->create();
    $pilot = Player::factory()->for($user)->verified()->create();
    $kill = Kill::factory()->create(['killer_id' => $pilot->id]);
    $other = User::factory()->create();
    $user->createToken('Other-PC', ['report-kills']);
    $other->createToken('Their-PC', ['report-kills']);
    $token = $user->createToken('Test-PC', ['report-kills']);

    // A copied token is not enough, not even one of a PC from before requests were signed.
    $this->withToken($token->plainTextToken)->deleteJson('/api/app/v1/account')->assertUnauthorized();
    $keys = sodium_crypto_sign_keypair();
    $token->accessToken->forceFill(['public_key' => base64_encode(sodium_crypto_sign_publickey($keys))])->save();
    $this->app['auth']->forgetGuards();
    $this->deleteJson('/api/app/v1/account')->assertUnauthorized();
    expect($user->fresh())->not->toBeNull();

    $this->app['auth']->forgetGuards();
    $signature = sodium_crypto_sign_detached(VerifyAppSignature::signedText('DELETE', '/api/app/v1/account', '[]'), sodium_crypto_sign_secretkey($keys));
    $this->withHeader(VerifyAppSignature::HEADER, base64_encode($signature))->deleteJson('/api/app/v1/account')->assertNoContent();

    expect(User::query()->pluck('id')->all())->toBe([$other->id])
        ->and(PersonalAccessToken::query()->pluck('name')->all())->toBe(['Their-PC'])
        ->and($pilot->refresh())->user_id->toBeNull()->verified_at->toBeNull()
        ->and($kill->fresh())->not->toBeNull()
        ->and(AuditEntry::query()->pluck('action')->all())->toBe([AuditAction::AccountDeleted]);

    // The log does not show which accounts were those of children.
    $this->app['auth']->forgetGuards();
    $this->actingAs($other, 'web')->delete('/account');
    [$byTheApp, $onThePage] = AuditEntry::query()->oldest('id')->get()
        ->map(fn (AuditEntry $entry): array => [$entry->action, $entry->actor_id === $entry->account_id, $entry->details])->all();
    expect($byTheApp)->toBe($onThePage);

    // An app that has lost the answer asks again, and learns that the account is gone.
    $this->app['auth']->forgetGuards();
    $this->withToken($token->plainTextToken)->deleteJson('/api/app/v1/account')->assertUnauthorized();
});

it('lets nobody in without a token of the app', function (): void {
    $this->getJson('/api/app/v1/session')->assertUnauthorized();
    $this->withToken('1|made-up')->getJson('/api/app/v1/session')->assertUnauthorized();
    $this->withToken('')->postJson('/api/app/v1/kills', [])->assertUnauthorized();
    $this->withToken('1|made-up')->deleteJson('/api/app/v1/account')->assertUnauthorized();
});

it('does not take a browser session for a token', function (): void {
    $this->actingAs(User::factory()->create(), 'web')->getJson('/api/app/v1/session')->assertUnauthorized();
});

it('refuses a token that may not report kills', function (): void {
    $this->withToken(User::factory()->create()->createToken('Other', ['something-else'])->plainTextToken)
        ->getJson('/api/app/v1/session')
        ->assertForbidden();
});
