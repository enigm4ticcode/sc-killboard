<?php

use App\Enums\KillStanding;
use App\Models\AppLink;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(fn () => $this->withoutVite());

it('lists the pilots and the connected apps of this person only', function (): void {
    $user = User::factory()->create();
    $vex = Player::factory()->for($user)->verified()->create(['name' => 'Sample_Vex']);
    Player::factory()->for($user)->create(['name' => 'Test-Maru']);
    Player::factory()->for(User::factory())->create(['name' => 'Example_Orrin']);
    Kill::factory()->count(2)->for($vex, 'killer')->create();
    Kill::factory()->for($vex, 'killer')->testServer()->create();
    Kill::factory()->for($vex, 'victim')->create();
    Kill::factory()->unconfirmed()->for($vex, 'killer')->create();
    Kill::factory()->for($vex, 'killer')->create(['standing' => KillStanding::TooMany]);
    Kill::factory()->atControls()->for($vex, 'killer')->create();

    $token = $user->createToken('Test-PC', ['report-kills'])->accessToken;
    User::factory()->create()->createToken('Other-PC', ['report-kills']);

    $this->actingAs($user)->get('/account')->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('Account', false)
        ->where('pilots', [
            ['name' => 'Sample_Vex', 'url' => '/players/Sample_Vex', 'verified' => true, 'kills' => ['total' => 4, 'confirmed' => 2]],
            ['name' => 'Test-Maru', 'url' => '/players/Test-Maru', 'verified' => false, 'kills' => ['total' => 0, 'confirmed' => 0]],
        ])
        ->where('apps', [[
            'id' => $token->id, 'name' => 'Test-PC', 'connectedAt' => $token->created_at->toJSON(), 'lastUsedAt' => null,
        ]]));
});

it('counts the kills of all pilots with one query', function (): void {
    $user = User::factory()->create();
    Player::factory()->count(6)->for($user)->create();
    DB::enableQueryLog();

    $this->actingAs($user)->get('/account')->assertOk();

    expect(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], '"kills"')))->toHaveCount(1);
});

it('disconnects an app', function (): void {
    $user = User::factory()->create();
    $user->createToken('Other-PC', ['report-kills']);
    $token = $user->createToken('Test-PC', ['report-kills']);

    $this->actingAs($user)->delete("/account/apps/{$token->accessToken->id}")
        ->assertRedirect(route('account'))
        ->assertSessionHas('status', 'app.disconnected');

    expect($user->tokens()->pluck('name')->all())->toBe(['Other-PC']);

    $this->app['auth']->forgetGuards();
    $this->withToken($token->plainTextToken)->getJson('/api/app/v1/session')->assertUnauthorized();
});

it('says that an app is disconnected when it was already', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('Test-PC', ['report-kills'])->accessToken;

    foreach (['the first click', 'the second'] as $click) {
        $this->actingAs($user)->delete("/account/apps/{$token->id}")
            ->assertRedirect(route('account'))
            ->assertSessionHas('status', 'app.disconnected');
    }
});

it('takes a number that is too long for an app for one that is gone', function (): void {
    $this->actingAs(User::factory()->create())->delete('/account/apps/'.str_repeat('9', 20))
        ->assertRedirect(route('account'))->assertSessionHas('status', 'app.disconnected');
});

it('does not disconnect an app of somebody else', function (): void {
    $token = User::factory()->create()->createToken('Other-PC', ['report-kills'])->accessToken;

    $this->actingAs(User::factory()->create())->delete("/account/apps/{$token->id}")->assertRedirect(route('account'));

    expect(PersonalAccessToken::query()->count())->toBe(1);
});

it('deletes the account but not the history', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $pilot = Player::factory()->for($user)->verified()->create();
    $kill = Kill::factory()->for($pilot, 'killer')->create(['reports_count' => 2]);

    foreach ([$user, $other] as $person) {
        $kill->reports()->create(['user_id' => $person->id, 'role' => 'witness', 'key' => str_repeat('a', 64), 'payload' => []]);
        $person->createToken('Test-PC', ['report-kills']);
        DB::table('sessions')->insert(['id' => "session-{$person->id}", 'user_id' => $person->id, 'payload' => '', 'last_activity' => 0]);
    }

    AppLink::query()->create([
        'device_code_hash' => str_repeat('a', 64), 'user_code' => 'KRT-4827', 'device_name' => 'Test-PC',
        'user_id' => $user->id, 'approved_at' => now(), 'expires_at' => now()->addMinutes(15),
    ]);

    $this->actingAs($user)->delete('/account')
        ->assertRedirect(route('home'))
        ->assertSessionHas('status', 'account.deleted');

    $this->assertGuest();

    expect(User::query()->pluck('id')->all())->toBe([$other->id])
        ->and(PersonalAccessToken::query()->pluck('tokenable_id')->all())->toBe([$other->id])
        ->and(DB::table('sessions')->pluck('user_id')->all())->toBe([$other->id])
        ->and(AppLink::query()->count())->toBe(0)
        ->and($kill->reports()->oldest('id')->pluck('user_id')->all())->toBe([null, $other->id])
        ->and($kill->reports()->oldest('id')->first()->former_account)->not->toBeNull()
        ->and($kill->fresh())->killer_id->toBe($pilot->id)->reports_count->toBe(2)
        ->and($pilot->fresh())->user_id->toBeNull()->verified_at->toBeNull();
});

it('is closed to guests', function (string $method, string $url): void {
    $this->call($method, $url)->assertRedirect(route('sign-in'));
})->with([
    ['GET', '/account'], ['DELETE', '/account'], ['DELETE', '/account/apps/1'], ['GET', '/verify'], ['POST', '/verify'], ['POST', '/sign-out'],
]);
