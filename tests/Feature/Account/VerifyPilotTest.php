<?php

use App\Jobs\RefreshPlayerProfile;
use App\Models\Kill;
use App\Models\Player;
use App\Models\PlayerGameId;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
});

function rsiAnswers(string $bio = '', int $status = 200, string $name = 'Sample_Vex'): void
{
    Http::fake(['robertsspaceindustries.com/*' => Http::response($status === 200 ? rsiProfilePage(name: $name, bio: $bio) : '', $status)]);
}

it('shows the same code until it was used', function (): void {
    $user = User::factory()->create(['rsi_code' => null]);
    Player::factory()->for($user)->verified()->create(['name' => 'Test-Maru']);
    Player::factory()->for($user)->create(['name' => 'Sample_Vex']);

    $this->actingAs($user)->get('/verify')->assertOk();
    $code = $user->fresh()->rsi_code;

    expect($code)->toMatch('/^[A-Z0-9]{10}$/');

    $this->get('/verify')->assertInertia(fn (Page $page) => $page
        ->component('VerifyPilot', false)
        ->where('pilot', 'Sample_Vex')
        ->where('code', "[sc-killboard:{$code}]")
        ->where('profileUrl', 'https://robertsspaceindustries.com/account/profile')
        ->where('verified', ['Test-Maru']));
});

it('fills in the pilot the link names', function (string $query, ?string $expected): void {
    $this->actingAs(User::factory()->create())->get("/verify?{$query}")
        ->assertInertia(fn (Page $page) => $page->where('pilot', $expected));
})->with([
    ['pilot=Example_Orrin', 'Example_Orrin'],
    ['pilot='.urlencode('<b>no</b>'), null],
    ['pilot[]=Example_Orrin', null],
    ['', null],
]);

it('verifies a pilot whose profile holds the code', function (): void {
    $user = User::factory()->create(['rsi_code' => 'ABCDEFGHJK']);
    rsiAnswers('I fly. [sc-killboard:ABCDEFGHJK] See you.');

    $this->actingAs($user)->post('/verify', ['pilot' => 'sample_vex'])
        ->assertRedirect(route('account'))
        ->assertSessionHas('status', 'verify.done');

    $player = Player::query()->sole();

    expect($player->name)->toBe('Sample_Vex')
        ->and($player->user_id)->toBe($user->id)
        ->and($player->verified_at)->not->toBeNull()
        ->and($user->fresh()->rsi_code)->toMatch('/^[A-Z0-9]{10}$/')->not->toBe('ABCDEFGHJK');

    Queue::assertPushed(RefreshPlayerProfile::class, fn (RefreshPlayerProfile $job): bool => $job->player->is($player));
});

it('takes the pilot from an account that claimed it before', function (bool $verified): void {
    $other = User::factory()->create();
    $player = Player::factory()->for($other)->create(['name' => 'Sample_Vex', 'verified_at' => $verified ? now()->subDay() : null]);
    PlayerGameId::query()->create(['environment' => 'LIVE', 'game_id' => '100000000009', 'player_id' => $player->id, 'confirmed_at' => now()]);
    // One under the number the site knows, one under an earlier number it has forgotten.
    $losses = [
        Kill::factory()->create(['victim_id' => $player->id, 'victim_game_id' => '100000000009']),
        Kill::factory()->create(['victim_id' => $player->id, 'victim_game_id' => '100000000008']),
    ];
    $kill = Kill::factory()->create(['killer_id' => $player->id]);
    $user = User::factory()->create(['rsi_code' => 'ABCDEFGHJK']);
    rsiAnswers('[sc-killboard:ABCDEFGHJK]');

    $this->actingAs($user)->post('/verify', ['pilot' => 'Sample_Vex'])->assertSessionHas('status', 'verify.done');

    expect($player->fresh()->user_id)->toBe($user->id)
        ->and($other->players()->count())->toBe(0)
        ->and($player->gameIds()->count())->toBe(0)
        ->and($losses[0]->fresh()->victim_id)->toBeNull()
        ->and($losses[1]->fresh()->victim_id)->toBeNull()
        ->and($kill->fresh()->killer_id)->toBe($player->id);
})->with(['not verified' => false, 'verified' => true]);

it('takes the ships the other account\'s app listed as lost off the pilot\'s page at once', function (): void {
    $player = Player::factory()->for(User::factory())->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['victim_id' => $player->id]);
    $user = User::factory()->create(['rsi_code' => 'ABCDEFGHJK']);
    rsiAnswers('[sc-killboard:ABCDEFGHJK]');

    expect($this->get('/players/Sample_Vex')->inertiaProps('tally.losses.total'))->toBe(1)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('feed.data'))->toHaveCount(1)
        ->and($this->get('/players/Sample_Vex?show=losses')->inertiaProps('feed.data'))->toHaveCount(1);

    $this->actingAs($user)->post('/verify', ['pilot' => 'Sample_Vex'])->assertSessionHas('status', 'verify.done');

    expect($this->get('/players/Sample_Vex')->inertiaProps('tally.losses.total'))->toBe(0)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('feed.data'))->toBe([])
        ->and($this->get('/players/Sample_Vex?show=losses')->inertiaProps('feed.data'))->toBe([]);
});

it('keeps the game numbers when the account already had the pilot', function (): void {
    $user = User::factory()->create(['rsi_code' => 'ABCDEFGHJK']);
    $player = Player::factory()->for($user)->create(['name' => 'Sample_Vex']);
    PlayerGameId::query()->create(['environment' => 'LIVE', 'game_id' => '100000000001', 'player_id' => $player->id, 'confirmed_at' => now()]);
    Kill::factory()->create(['victim_id' => $player->id]);
    rsiAnswers('[sc-killboard:ABCDEFGHJK]');

    $this->actingAs($user)->post('/verify', ['pilot' => 'Sample_Vex'])->assertSessionHas('status', 'verify.done');

    expect($player->gameIds()->count())->toBe(1)->and($player->losses()->count())->toBe(1);
});

it('says what is wrong and changes nothing', function (Closure $answer, string $error): void {
    $other = User::factory()->create();
    $player = Player::factory()->for($other)->create(['name' => 'Sample_Vex']);
    $user = User::factory()->create(['rsi_code' => 'ABCDEFGHJK']);
    $answer();

    $this->actingAs($user)->post('/verify', ['pilot' => 'Sample_Vex'])
        ->assertRedirect(route('verify', ['pilot' => 'Sample_Vex']))
        ->assertSessionHas('error', $error)
        ->assertSessionMissing('status');

    expect($player->fresh())->user_id->toBe($other->id)->verified_at->toBeNull()
        ->and($user->fresh()->rsi_code)->toBe('ABCDEFGHJK');

    Queue::assertNothingPushed();
})->with([
    'no such pilot' => [fn () => rsiAnswers(status: 404), 'verify.not_found'],
    'empty bio' => [fn () => rsiAnswers(), 'verify.code_missing'],
    'the code of somebody else' => [fn () => rsiAnswers('[sc-killboard:ZZZZZZZZZZ]'), 'verify.code_missing'],
    'only part of the code' => [fn () => rsiAnswers('[sc-killboard:ABCDE]'), 'verify.code_missing'],
    'the code without its frame' => [fn () => rsiAnswers('ABCDEFGHJK'), 'verify.code_missing'],
    'RSI is down' => [fn () => rsiAnswers(status: 503), 'verify.unreachable'],
]);

it('cannot be passed with a code nobody was given yet', function (): void {
    $user = User::factory()->create(['rsi_code' => null]);
    rsiAnswers('[sc-killboard:]');

    $this->actingAs($user)->post('/verify', ['pilot' => 'Sample_Vex'])->assertSessionHas('error', 'verify.code_missing');
});

it('checks the spelling before it asks RSI', function (mixed $pilot): void {
    Http::fake();

    $this->actingAs(User::factory()->create())->post('/verify', ['pilot' => $pilot])
        ->assertSessionHasErrors(['pilot' => __('site.flash.verify.not_found')]);

    Http::assertNothingSent();
})->with(['', 'Sample Vex', '../../account', 'Sample_Vex?x=1', [['Sample_Vex']]]);

it('allows six checks a minute for each person', function (): void {
    rsiAnswers();
    $this->actingAs(User::factory()->create(['rsi_code' => 'ABCDEFGHJK']));

    foreach (range(1, 6) as $ignored) {
        $this->post('/verify', ['pilot' => 'Sample_Vex'])->assertRedirect();
    }

    $this->post('/verify', ['pilot' => 'Sample_Vex'])->assertTooManyRequests();
    $this->actingAs(User::factory()->create())->post('/verify', ['pilot' => 'Sample_Vex'])->assertRedirect();
});
