<?php

use App\Enums\KillStanding;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Services\Board;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

beforeEach(fn () => $this->withoutVite());

it('ranks by kills within the period and on real servers only', function () {
    $first = Player::factory()->create(['name' => 'Sample_Vex']);
    $second = Player::factory()->create(['name' => 'Test-Maru']);
    Kill::factory()->count(2)->create(['killer_id' => $first->id]);
    Kill::factory()->create(['killer_id' => $second->id, 'environment' => 'HOTFIX']);
    Kill::factory()->count(3)->testServer()->create(['killer_id' => $second->id]);
    Kill::factory()->count(2)->create(['killer_id' => $second->id, 'destroyed_at' => now()->subDays(20)]);
    Kill::factory()->count(5)->create(['killer_id' => $second->id, 'destroyed_at' => now()->subDays(60)]);

    $ranking = fn (string $period): array => array_column(
        array_map(fn (array $row): array => [$row['pilot']['name'], $row['kills']], app(Board::class)->rankings($period)['pilots']), 1, 0,
    );

    expect($ranking('week'))->toBe(['Sample_Vex' => 2, 'Test-Maru' => 1])
        ->and($ranking('month'))->toBe(['Test-Maru' => 3, 'Sample_Vex' => 2])
        ->and($ranking('all'))->toBe(['Test-Maru' => 8, 'Sample_Vex' => 2]);
});

it('counts confirmed kills only, and lists the others all the same', function () {
    $pilot = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['killer_id' => $pilot->id]);
    Kill::factory()->unconfirmed()->count(2)->create(['killer_id' => $pilot->id]);
    Kill::factory()->create(['killer_id' => $pilot->id, 'standing' => KillStanding::TooMany]);
    Kill::factory()->create(['killer_id' => $pilot->id, 'standing' => KillStanding::SameVictim]);

    $board = app(Board::class);
    $rankings = $board->rankings('week');

    expect($rankings['pilots'])->toHaveCount(1)
        ->and($rankings['pilots'][0]['kills'])->toBe(1)
        ->and(array_sum(array_column($rankings['ships'], 'count')))->toBe(1)
        ->and($board->pilotFacts($pilot)['tally'])->toBe(['kills' => 1, 'losses' => 0, 'waiting' => 2])
        ->and($board->activity()['kills'])->toBe(5)
        ->and($board->feed('/kills')['data'])->toHaveCount(5);
});

it('counts every reported kill for a place, and confirmed kills only for the pilots and ships there', function () {
    $pilot = Player::factory()->create(['name' => 'Sample_Vex']);
    $at = fn (array $with = []): array => ['killer_id' => $pilot->id, 'system' => 'Stanton', 'place' => 'Yela', 'destroyed_at' => now()->subHour(), ...$with];
    Kill::factory()->create($at());
    Kill::factory()->unconfirmed()->count(2)->create($at());
    Kill::factory()->create($at(['standing' => KillStanding::TooMany]));
    Kill::factory()->unconfirmed()->create($at(['destroyed_at' => now()->subDays(3)]));
    Kill::factory()->unconfirmed()->testServer()->create($at());

    $board = app(Board::class);
    $yela = [['system' => 'Stanton', 'place' => 'Yela', 'url' => '/systems/Stanton/Yela', 'kills' => 4]];
    $place = $board->placeFacts('Stanton', 'Yela');

    expect($board->dangerousPlaces())->toBe($yela)
        ->and($place['tally'])->toBe(['day' => 4, 'week' => 5, 'all' => 5])
        ->and(array_column($place['pilots'], 'kills'))->toBe([1])
        ->and(array_column($place['ships'], 'count'))->toBe([1])
        ->and($board->placeFacts('Stanton', null)['places'])->toBe([[...$yela[0], 'kills' => 5]])
        ->and($board->rankings('week')['places'])->toBe([[...$yela[0], 'kills' => 5]])
        ->and(array_column($board->rankings('week')['pilots'], 'kills'))->toBe([1]);
});

it('ranks organizations by the ships their members lost, within the period and on real servers only', function () {
    $wing = Player::factory()->for(Organization::factory()->create(['name' => 'Sample Wing']))->create();
    $fleet = Organization::factory()->create(['name' => 'Test Fleet']);
    $one = Player::factory()->for($fleet)->create();
    $other = Player::factory()->for($fleet)->create();
    Kill::factory()->count(2)->create(['victim_id' => $wing->id]);
    Kill::factory()->create(['victim_id' => $one->id, 'environment' => 'HOTFIX']);
    Kill::factory()->count(3)->testServer()->create(['victim_id' => $one->id]);
    Kill::factory()->count(2)->create(['victim_id' => $other->id, 'destroyed_at' => now()->subDays(20)]);
    Kill::factory()->count(5)->create(['victim_id' => $one->id, 'destroyed_at' => now()->subDays(60)]);

    $ranking = fn (string $period): array => array_column(
        array_map(fn (array $row): array => [$row['organization']['name'], $row['losses']], app(Board::class)->rankings($period)['organizationLosses']), 1, 0,
    );

    expect($ranking('week'))->toBe(['Sample Wing' => 2, 'Test Fleet' => 1])
        ->and($ranking('month'))->toBe(['Test Fleet' => 3, 'Sample Wing' => 2])
        ->and($ranking('all'))->toBe(['Test Fleet' => 8, 'Sample Wing' => 2]);
});

it('counts a lost ship for an organization only when the kill is confirmed', function () {
    $pilot = Player::factory()->for(Organization::factory())->create();
    Kill::factory()->create(['victim_id' => $pilot->id]);
    Kill::factory()->unconfirmed()->count(2)->create(['victim_id' => $pilot->id]);
    Kill::factory()->create(['victim_id' => $pilot->id, 'standing' => KillStanding::TooMany]);
    Kill::factory()->create(['victim_id' => $pilot->id, 'standing' => KillStanding::SameVictim]);

    expect(array_column(app(Board::class)->rankings('week')['organizationLosses'], 'losses'))->toBe([1]);
});

it('counts a lost ship for no organization when its pilot shows none', function () {
    $member = Player::factory()->for(Organization::factory())->create();
    Kill::factory()->create(['killer_id' => $member->id, 'victim_id' => Player::factory()->create()->id]);
    Kill::factory()->create(['killer_id' => $member->id, 'victim_id' => null]);

    $rankings = app(Board::class)->rankings('week');

    expect(array_column($rankings['organizations'], 'kills'))->toBe([2])
        ->and($rankings['organizationLosses'])->toBe([]);
});

it('counts a kill inside one organization as a kill for it and as a lost ship for it', function () {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    [$killer, $victim] = Player::factory()->count(2)->for($organization)->create();
    Kill::factory()->create(['killer_id' => $killer->id, 'victim_id' => $victim->id]);

    $rankings = app(Board::class)->rankings('week');

    expect(array_map(fn (array $row): array => [$row['organization']['sid'], $row['kills']], $rankings['organizations']))->toBe([['TESTORG', 1]])
        ->and(array_map(fn (array $row): array => [$row['organization']['sid'], $row['losses']], $rankings['organizationLosses']))->toBe([['TESTORG', 1]]);
});

it('shows what each ranked pilot destroyed most, at most eight types', function () {
    $pilot = Player::factory()->create();
    $ships = Ship::factory()->count(10)->create();
    foreach ($ships as $ship) {
        Kill::factory()->create(['killer_id' => $pilot->id, 'ship_id' => $ship->id]);
    }
    Kill::factory()->create(['killer_id' => $pilot->id, 'ship_id' => $ships[9]->id]);

    $marks = app(Board::class)->rankings('week')['pilots'][0]['marks'];

    expect($marks)->toHaveCount(8)
        ->and($marks[0]['ship']['name'])->toBe($ships[9]->name)
        ->and($marks[0]['count'])->toBe(2);
});

it('fills every list of the leaderboards page', function () {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    $pilot = Player::factory()->for($organization)->create();
    $small = Ship::factory()->create(['length' => 20]);
    $big = Ship::factory()->create(['length' => 200]);
    $unknownSize = Ship::factory()->create(['length' => null]);
    Kill::factory()->count(2)->create(['killer_id' => $pilot->id, 'ship_id' => $small->id, 'place' => 'Yela']);
    $biggest = Kill::factory()->create(['killer_id' => $pilot->id, 'ship_id' => $big->id, 'place' => 'Daymar']);
    Kill::factory()->create(['victim_id' => $pilot->id, 'ship_id' => $unknownSize->id, 'place' => null, 'system' => null]);

    $this->get('/leaderboards')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Leaderboards', false)
        ->where('period', 'week')
        ->where('organizations', [['organization' => ['name' => $organization->name, 'sid' => 'TESTORG', 'url' => '/organizations/TESTORG', 'icon' => null], 'kills' => 3]])
        ->where('organizationLosses', [['organization' => ['name' => $organization->name, 'sid' => 'TESTORG', 'url' => '/organizations/TESTORG', 'icon' => null], 'losses' => 1]])
        ->where('places', [
            ['system' => 'Stanton', 'place' => 'Yela', 'url' => '/systems/Stanton/Yela', 'kills' => 2],
            ['system' => 'Stanton', 'place' => 'Daymar', 'url' => '/systems/Stanton/Daymar', 'kills' => 1],
        ])
        ->where('ships.0.ship.id', $small->id)
        ->where('ships.0.count', 2)
        // Two small ships of one type count once, with the later kill.
        ->has('biggest', 2)
        ->where('biggest.0.id', $biggest->id)
        ->where('biggest.1.ship.id', $small->id));
});

it('accepts known periods only', function (string $query, string $period) {
    expect($this->get("/leaderboards{$query}")->assertOk()->inertiaProps('period'))->toBe($period);
})->with([['', 'week'], ['?period=month', 'month'], ['?period=all', 'all'], ['?period=year', 'week'], ['?period[]=all', 'week']]);

it('shows the best ten pilots of the week and at most five places on the home page', function () {
    foreach (range(1, 12) as $number) {
        Kill::factory()->create(['place' => "Place {$number}", 'destroyed_at' => now()->subHours($number)]);
    }

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('top', 10)->has('places', 5)->has('ships', 5)->has('biggest', 6));
});

it('names the places with the most kills of the past 24 hours on the home page', function () {
    $at = fn (string $place, int $hoursAgo, int $count = 1) => Kill::factory()->count($count)->create([
        'place' => $place, 'system' => 'Pyro', 'destroyed_at' => now()->subHours($hoursAgo),
    ]);
    $at('Ruin Station', hoursAgo: 23, count: 3);
    $at('Checkmate Station', hoursAgo: 1, count: 2);
    $at('Yesterday Station', hoursAgo: 25, count: 9);
    Kill::factory()->count(5)->testServer()->create(['place' => 'Test Station', 'destroyed_at' => now()]);
    Kill::factory()->count(5)->create(['place' => null, 'destroyed_at' => now()]);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('places', [
        ['system' => 'Pyro', 'place' => 'Ruin Station', 'url' => '/systems/Pyro/Ruin%20Station', 'kills' => 3],
        ['system' => 'Pyro', 'place' => 'Checkmate Station', 'url' => '/systems/Pyro/Checkmate%20Station', 'kills' => 2],
    ]));
});

it('counts the past week', function () {
    $organization = Organization::factory()->create();
    $both = Player::factory()->for($organization)->create();
    $friend = Player::factory()->for($organization)->create();
    $ship = Ship::factory()->create();
    Kill::factory()->create(['killer_id' => $both->id, 'victim_id' => $friend->id, 'ship_id' => $ship->id]);
    Kill::factory()->create(['victim_id' => $both->id, 'ship_id' => $ship->id, 'place' => 'Yela']);
    Kill::factory()->create(['killer_id' => $both->id, 'victim_id' => null, 'place' => null]);
    Kill::factory()->create(['destroyed_at' => now()->subDays(8)]);
    Kill::factory()->testServer()->create();

    expect(app(Board::class)->activity())->toBe(['kills' => 3, 'pilots' => 3, 'organizations' => 1, 'ships' => 2, 'places' => 2]);
});

it('forgets a dangerous place once its kills are a day old', function () {
    Kill::factory()->create(['place' => 'Ruin Station', 'destroyed_at' => now()->subHours(23)]);
    expect(app(Board::class)->dangerousPlaces())->toHaveCount(1);

    $this->travel(2)->hours();

    expect(app(Board::class)->dangerousPlaces())->toBe([]);
});

it('shows a new kill at once and leaves the rankings alone', function () {
    $board = app(Board::class);
    Kill::factory()->create();
    $board->rankings('week');
    $before = $board->latestId();

    $new = Kill::factory()->create(['destroyed_at' => now()]);
    expect($board->latestId())->toBe($before);

    $board->refresh();
    expect($board->latestId())->toBe($new->id)
        ->and($board->latest()['id'])->toBe($new->id)
        ->and($board->rankings('week')['pilots'])->toHaveCount(1);
});

it('shows a new kill after a few seconds even when nobody calls refresh', function () {
    $board = app(Board::class);
    expect($board->latestId())->toBe(0);
    $kill = Kill::factory()->create();

    $this->travel(16)->seconds();

    expect($board->latestId())->toBe($kill->id);
});

it('serves an old ranking at once and rebuilds it after the response', function () {
    Kill::factory()->create();
    $this->get('/leaderboards')->assertInertia(fn (AssertableInertia $page) => $page->has('pilots', 1));
    Kill::factory()->create();

    $this->travel(61)->seconds();

    $this->get('/leaderboards')->assertInertia(fn (AssertableInertia $page) => $page->has('pilots', 1));
    $this->get('/leaderboards')->assertInertia(fn (AssertableInertia $page) => $page->has('pilots', 2));
});

it('counts a ship that was just lost for its organization when the rankings are rebuilt, not at once', function () {
    $pilot = Player::factory()->for(Organization::factory())->create();
    Kill::factory()->create(['victim_id' => $pilot->id]);
    $lost = fn (): array => array_column($this->get('/leaderboards')->inertiaProps('organizationLosses'), 'losses');
    expect($lost())->toBe([1]);

    Kill::factory()->create(['victim_id' => $pilot->id, 'destroyed_at' => now()]);
    app(Board::class)->refresh();
    expect($lost())->toBe([1]);

    $this->travel(61)->seconds();

    expect($lost())->toBe([1])
        ->and($lost())->toBe([2]);
});

it('stores nothing but plain arrays in the cache', function () {
    config(['killboard.cache_store' => 'file', 'cache.stores.file.path' => $folder = storage_path('framework/testing/board-cache'), 'cache.stores.file.lock_path' => $folder]);
    Kill::factory()->create(['ship_id' => Ship::factory()->create()->id]);

    try {
        $fresh = [app(Board::class)->rankings('week'), app(Board::class)->latest()];
        DB::enableQueryLog();
        $stored = [app(Board::class)->rankings('week'), app(Board::class)->latest()];

        expect($stored)->toBe($fresh)->and(DB::getQueryLog())->toBe([]);
    } finally {
        File::deleteDirectory($folder);
    }
});

it('waits for another visitor who is already building the feed, but not forever', function () {
    Kill::factory()->create();
    $lock = Cache::store('array')->lock('board.front.lock', 60);
    $lock->get();

    expect(app(Board::class)->latest())->not->toBeNull();
    $lock->release();
});
