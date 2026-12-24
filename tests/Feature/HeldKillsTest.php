<?php

use App\Enums\HoldDelay;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Protection;
use App\Models\Ship;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/pages.php';

/*
| The kills a protected player is part of appear later. Vex is the one who can be protected, Maru and Nyx are others.
*/
beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->travelTo('2026-03-10 12:00:00');
    [$ofVex, $ofMaru, $ofNyx] = Organization::factory()->count(3)->create()->all();
    $this->vex = User::factory()->create(['name' => 'Vex']);
    $this->maru = User::factory()->create(['name' => 'Maru']);
    $this->vexPilot = Player::factory()->for($ofVex)->create(['name' => 'Sample_Vex', 'user_id' => $this->vex->id]);
    $this->maruPilot = Player::factory()->for($ofMaru)->create(['name' => 'Test-Maru', 'user_id' => $this->maru->id]);
    $this->nyxPilot = Player::factory()->for($ofNyx)->create(['name' => 'Nyx']);
    [$this->mantis, $this->arrow] = Ship::factory()->count(2)->create()->all();

    // Without a victim too: nobody knows whose ship it was, as long as the owner's app has reported nothing.
    $this->others = [
        killAgo(5, $this->maruPilot, $this->nyxPilot),
        killAgo(3, $this->nyxPilot, null, ['standing' => 'unconfirmed']),
        killAgo(50, $this->vexPilot, $this->maruPilot),
        killAgo(180, $this->nyxPilot, $this->vexPilot),
    ];
    $this->pages = pagesWithKills($this->others[0], $ofVex, $ofMaru, $this->mantis, $this->arrow);
});

function killAgo(float $minutes, ?Player $killer, ?Player $victim, array $with = []): Kill
{
    return Kill::factory()->create([
        'killer_id' => $killer?->id, 'victim_id' => $victim?->id, 'ship_id' => test()->mantis->id, 'killer_ship_id' => test()->arrow->id,
        'destroyed_at' => now()->subMilliseconds((int) ($minutes * 60000)), ...$with,
    ]);
}

function protect(User $user, HoldDelay $delay = HoldDelay::HalfHour, int $days = 30): Protection
{
    return Protection::factory()->for($user)->create(['delay' => $delay, 'ends_at' => now()->addDays($days)]);
}

/**
 * The kills that are on the board now, of those given.
 *
 * @param  list<Kill>  $kills
 * @return list<int> their places in the list
 */
function shownOf(array $kills): array
{
    return array_keys(array_filter($kills, fn (Kill $kill): bool => test()->get("/kills/{$kill->id}")->status() === 200));
}

it('shows every page as if the held kills had never been, and as before when nobody is protected', function (Closure $who, Closure $held): void {
    $kills = $held();
    $before = everyPage();
    $protections = array_map(protect(...), $who());
    $during = everyPage();
    Protection::query()->whereKey(array_column($protections, 'id'))->delete();
    $after = everyPage();
    Kill::query()->whereKey(array_column($kills, 'id'))->delete();
    $without = everyPage();

    expect($during)->toBe($without)->not->toBe($before)->and($after)->toBe($before)
        ->and(array_filter($before, fn (array $page): bool => $page[0] !== 200))->toBe([])
        // To be sure that the pages say anything about these kills at all.
        ->and($during['/systems/Pyro'][0])->toBe(404)
        ->and($before['/leaderboards'])->not->toBe($during['/leaderboards'])
        ->and(array_filter($during, fn (array $page): bool => $page[0] >= 500))->toBe([]);
})->with([
    'the killer is protected' => [fn (): array => [test()->vex], fn (): array => [
        killAgo(10, test()->vexPilot, test()->maruPilot),
        killAgo(20, test()->vexPilot, test()->nyxPilot, ['standing' => 'unconfirmed', 'system' => 'Pyro', 'place' => 'Ruin Station']),
        killAgo(15, test()->vexPilot, null, ['standing' => 'unconfirmed']),
        killAgo(12, test()->vexPilot, test()->maruPilot, ['environment' => 'PTU']),
    ]],
    'the victim is protected' => [fn (): array => [test()->vex], fn (): array => [
        killAgo(10, test()->maruPilot, test()->vexPilot),
        killAgo(20, test()->nyxPilot, test()->vexPilot, ['standing' => 'unconfirmed', 'system' => 'Pyro', 'place' => 'Ruin Station']),
        killAgo(15, null, test()->vexPilot, ['standing' => 'unconfirmed']),
    ]],
    'both are protected' => [fn (): array => [test()->vex, test()->maru], fn (): array => [
        test()->others[0],
        killAgo(10, test()->vexPilot, test()->maruPilot),
        killAgo(20, test()->maruPilot, test()->vexPilot, ['standing' => 'unconfirmed', 'system' => 'Pyro', 'place' => 'Ruin Station']),
    ]],
]);

it('holds a kill for as long as was chosen, from the time of the kill', function (HoldDelay $delay, int $minutes): void {
    protect($this->vex, $delay);
    $kills = [killAgo($minutes, $this->vexPilot, $this->maruPilot), killAgo($minutes - 0.001, $this->vexPilot, $this->maruPilot), killAgo($minutes - 0.001, $this->maruPilot, $this->vexPilot)];

    expect(shownOf($kills))->toBe([0]);
    $this->travel(1)->seconds();
    expect(shownOf($kills))->toBe([0, 1, 2]);
})->with([
    '15 minutes' => [HoldDelay::QuarterHour, 15],
    '30 minutes' => [HoldDelay::HalfHour, 30],
    '1 hour' => [HoldDelay::OneHour, 60],
    '2 hours' => [HoldDelay::TwoHours, 120],
    '3 hours' => [HoldDelay::ThreeHours, 180],
    '6 hours' => [HoldDelay::SixHours, 360],
    '12 hours' => [HoldDelay::TwelveHours, 720],
    '24 hours' => [HoldDelay::OneDay, 1440],
]);

it('has every delay there is in the test above, and none is longer than the longest', function (): void {
    expect(HoldDelay::cases())->toHaveCount(8)
        ->and(max(array_map(fn (HoldDelay $delay): int => $delay->minutes(), HoldDelay::cases())))->toBe(HoldDelay::longest()->minutes());
});

it('shows a kill when the protection ends before its delay is over', function (): void {
    Protection::factory()->for($this->vex)->create(['delay' => HoldDelay::OneDay, 'ends_at' => now()->addMinutes(10)]);
    $kill = killAgo(1, $this->vexPilot, $this->maruPilot);

    $this->travel(599)->seconds();
    expect(shownOf([$kill]))->toBe([]);
    $this->travel(1)->seconds();
    expect(shownOf([$kill]))->toBe([0]);
});

it('goes by the longer delay when both pilots are protected', function (): void {
    protect($this->vex, HoldDelay::QuarterHour);
    protect($this->maru, HoldDelay::OneHour);
    $kill = killAgo(20, $this->vexPilot, $this->maruPilot);

    expect(shownOf([$kill]))->toBe([]);
    $this->travel(40)->minutes();
    expect(shownOf([$kill]))->toBe([0]);
});

it('keeps a kill hidden while a ban lasts, also when its hold is over', function (): void {
    protect($this->maru, HoldDelay::QuarterHour);
    $kill = killAgo(10, $this->vexPilot, $this->maruPilot);
    DB::table('bans')->insert(['user_id' => $this->vex->id, 'person' => 'x', 'player_id' => $this->vexPilot->id, 'began_at' => now()]);

    $this->travel(20)->minutes();
    expect(shownOf([$kill]))->toBe([]);
    DB::table('bans')->delete();
    expect(shownOf([$kill]))->toBe([0]);
});
