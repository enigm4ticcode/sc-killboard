<?php

use App\Enums\KillStanding;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Services\Board;
use Illuminate\Support\Arr;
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
        array_map(fn (array $row): array => [$row['pilot']['name'], $row['kills']], app(Board::class)->rankings('confirmed', $period)['pilots']), 1, 0,
    );

    expect($ranking('week'))->toBe(['Sample_Vex' => 2, 'Test-Maru' => 1])
        ->and($ranking('month'))->toBe(['Test-Maru' => 3, 'Sample_Vex' => 2])
        ->and($ranking('all'))->toBe(['Test-Maru' => 8, 'Sample_Vex' => 2]);
});

/**
 * One pilot's kills of every kind: 1 confirmed, 2 unconfirmed, 3 suspicious (one of them unconfirmed), 1 on a test
 * server and 1 that is on the board nowhere. The ships lost are all of one pilot, and all of one type.
 *
 * @return array{Player, Player}
 */
function killsOfEveryKind(): array
{
    [$killer, $victim] = Player::factory()->count(2)->for(Organization::factory())->create();
    $kill = ['killer_id' => $killer->id, 'victim_id' => $victim->id, 'ship_id' => Ship::factory()->create()->id, 'killer_ship_id' => Ship::factory()->create()->id];
    Kill::factory()->create($kill);
    Kill::factory()->unconfirmed()->count(2)->create($kill);
    Kill::factory()->create([...$kill, 'standing' => KillStanding::TooMany]);
    Kill::factory()->create([...$kill, 'standing' => KillStanding::SameVictim]);
    Kill::factory()->unconfirmed()->create([...$kill, 'suspicion' => KillStanding::TooMany]);
    Kill::factory()->testServer()->create($kill);
    Kill::factory()->atControls()->create($kill);

    return [$killer, $victim];
}

it('puts a kill on the leaderboard of its kind, and a suspicious one on neither', function (string $name, int $kills) {
    killsOfEveryKind();

    $board = app(Board::class)->rankings($name, 'week');

    expect(array_column($board['pilots'], 'kills'))->toBe([$kills])
        ->and($board['pilots'][0])->not->toHaveKey('confirmed')
        ->and(array_column($board['pilots'][0]['marks'], 'count'))->toBe([$kills])
        ->and(array_column($board['organizations'], 'kills'))->toBe([$kills])
        ->and(array_column($board['organizationLosses'], 'losses'))->toBe([$kills])
        ->and(array_column($board['ships'], 'count'))->toBe([$kills])
        ->and(array_column($board['places'], 'kills'))->toBe([$kills])
        ->and(array_column($board['biggest'], 'standing'))->toBe([$name === 'confirmed' ? 'counted' : 'unconfirmed'])
        ->and($board['other'])->toBeTrue();
})->with([['unconfirmed', 2], ['confirmed', 1]]);

it('counts all kills everywhere else, and says how many of them are confirmed', function () {
    [$killer, $victim] = killsOfEveryKind();
    $board = app(Board::class);
    $ship = fn (string $column): Ship => Ship::query()->findOrFail(Kill::query()->value($column));
    $none = ['total' => 0, 'confirmed' => 0];
    $six = ['total' => 6, 'confirmed' => 1];

    $pilot = $board->pilotFacts($killer);
    $organization = $board->organizationFacts($killer->organization);
    $lost = $board->shipFacts($ship('ship_id'));
    $place = $board->placeFacts('Stanton', 'Daymar');
    $activity = $board->activity();

    expect($pilot['tally'])->toBe(['kills' => $six, 'losses' => $none])
        ->and($board->pilotFacts($victim)['tally'])->toBe(['kills' => $none, 'losses' => $six])
        ->and([$pilot['marks'][0]['count'], $pilot['flown'][0]['count'], $pilot['places'][0]['kills']])->toBe([6, 6, 6])
        ->and($organization['tally'])->toBe(['kills' => $six, 'losses' => $six])
        ->and([$organization['pilots'][0]['kills'], $organization['pilots'][0]['confirmed']])->toBe([6, 1])
        ->and([$organization['marks'][0]['count'], $organization['places'][0]['kills']])->toBe([6, 6])
        ->and($lost['tally'])->toBe(['kills' => $none, 'losses' => $six])
        ->and($board->shipFacts($ship('killer_ship_id'))['tally'])->toBe(['kills' => $six, 'losses' => $none])
        ->and([$lost['pilots'][0]['kills'], $lost['pilots'][0]['confirmed'], $lost['places'][0]['kills']])->toBe([6, 1, 6])
        ->and($place['tally']['all'])->toBe($six)
        ->and([$place['pilots'][0]['kills'], $place['pilots'][0]['confirmed'], $place['ships'][0]['count']])->toBe([6, 1, 6])
        ->and([$activity['kills'], $activity['confirmed']])->toBe([6, 1])
        ->and($board->shipsOfTheWeek()['ships'][0]['count'])->toBe(6)
        // A list has the kills of test servers too, with a label.
        ->and($board->feed('/kills')['data'])->toHaveCount(7);
});

it('moves a kill from the leaderboard of unconfirmed kills to the other one when it is confirmed', function () {
    $kill = Kill::factory()->unconfirmed()->create();
    $pilots = fn (): array => array_map(fn (string $board): int => count(app(Board::class)->rankings($board, 'week')['pilots']), Board::BOARDS);
    expect($pilots())->toBe([1, 0]);

    $kill->update(['standing' => KillStanding::Counted]);
    $this->travel(601)->seconds();

    expect($pilots())->toBe([0, 1]);
});

it('counts a kill for its place and its pilot in the same way', function () {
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
        ->and($place['tally'])->toBe([
            'day' => ['total' => 4, 'confirmed' => 1], 'week' => ['total' => 5, 'confirmed' => 1], 'all' => ['total' => 5, 'confirmed' => 1],
        ])
        ->and(array_column($place['pilots'], 'kills'))->toBe([5])
        ->and(array_sum(array_column($place['ships'], 'count')))->toBe(5)
        ->and($board->placeFacts('Stanton', null)['places'])->toBe([[...$yela[0], 'kills' => 5]])
        ->and($board->rankings('unconfirmed', 'week')['places'])->toBe([[...$yela[0], 'kills' => 3]])
        ->and($board->rankings('confirmed', 'week')['places'])->toBe([[...$yela[0], 'kills' => 1]]);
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
        array_map(fn (array $row): array => [$row['organization']['name'], $row['losses']], app(Board::class)->rankings('confirmed', $period)['organizationLosses']), 1, 0,
    );

    expect($ranking('week'))->toBe(['Sample Wing' => 2, 'Test Fleet' => 1])
        ->and($ranking('month'))->toBe(['Test Fleet' => 3, 'Sample Wing' => 2])
        ->and($ranking('all'))->toBe(['Test Fleet' => 8, 'Sample Wing' => 2]);
});

it('counts a lost ship for no organization when its pilot shows none', function () {
    $member = Player::factory()->for(Organization::factory())->create();
    Kill::factory()->create(['killer_id' => $member->id, 'victim_id' => Player::factory()->create()->id]);
    Kill::factory()->create(['killer_id' => $member->id, 'victim_id' => null]);

    $rankings = app(Board::class)->rankings('confirmed', 'week');

    expect(array_column($rankings['organizations'], 'kills'))->toBe([2])
        ->and($rankings['organizationLosses'])->toBe([]);
});

it('counts a kill inside one organization as a kill for it and as a lost ship for it', function () {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    [$killer, $victim] = Player::factory()->count(2)->for($organization)->create();
    Kill::factory()->create(['killer_id' => $killer->id, 'victim_id' => $victim->id]);

    $rankings = app(Board::class)->rankings('confirmed', 'week');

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

    $marks = app(Board::class)->rankings('confirmed', 'week')['pilots'][0]['marks'];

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

    $this->get('/leaderboards?kills=confirmed')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Leaderboards', false)
        ->where('board', 'confirmed')
        ->where('period', 'week')
        ->where('other', false)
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

it('shows unconfirmed kills unless the visitor chooses the confirmed ones', function (string $query, string $board) {
    expect($this->get("/leaderboards{$query}")->assertOk()->inertiaProps('board'))->toBe($board);
})->with([['', 'unconfirmed'], ['?kills=confirmed', 'confirmed'], ['?kills=confirmed&period=all', 'confirmed'], ['?kills=all', 'unconfirmed'], ['?kills[]=confirmed', 'unconfirmed']]);

it('says of an empty leaderboard whether the other one has anybody in this period', function () {
    $confirmed = fn (string $period): array => array_values(Arr::only($this->get("/leaderboards?kills=confirmed&period={$period}")->inertiaProps(), ['pilots', 'other']));
    Kill::factory()->unconfirmed()->create(['destroyed_at' => now()->subDays(20)]);
    // On neither board, so there is nothing to offer.
    Kill::factory()->unconfirmed()->create(['suspicion' => KillStanding::SameVictim]);

    expect($confirmed('week'))->toBe([[], false])
        ->and($confirmed('month'))->toBe([[], true]);
});

it('shows the best five of the week on both leaderboards and at most five places on the home page', function () {
    foreach (range(1, 6) as $number) {
        $kill = ['place' => "Place {$number}", 'destroyed_at' => now()->subHours($number)];
        Kill::factory()->create([...$kill, 'killer_id' => Player::factory()->for(Organization::factory())->create()->id]);
        Kill::factory()->unconfirmed()->count(2)->create([...$kill, 'killer_id' => Player::factory()->for(Organization::factory())->create()->id]);
    }

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('top.unconfirmed', 5)->where('top.unconfirmed.0.kills', 2)
        ->has('top.confirmed', 5)->where('top.confirmed.0.kills', 1)
        ->has('organizations.unconfirmed', 5)->where('organizations.unconfirmed.0.kills', 2)
        ->has('organizations.confirmed', 5)->where('organizations.confirmed.0.kills', 1)
        ->has('places', 5)->has('ships', 5)->has('biggest', 6));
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
    $stranger = Player::factory()->for(Organization::factory())->create();
    Kill::factory()->create(['killer_id' => $both->id, 'victim_id' => $friend->id, 'ship_id' => $ship->id]);
    Kill::factory()->create(['victim_id' => $stranger->id, 'ship_id' => $ship->id, 'place' => 'Yela']);
    Kill::factory()->create(['killer_id' => $both->id, 'victim_id' => null, 'place' => null]);
    Kill::factory()->create(['destroyed_at' => now()->subDays(8)]);
    Kill::factory()->testServer()->create();

    // The pilots are those who destroyed a ship, and the organizations are theirs. The friend and the stranger only
    // lost one.
    expect(app(Board::class)->activity())->toBe(['kills' => 3, 'confirmed' => 3, 'pilots' => 2, 'organizations' => 1, 'ships' => 2, 'places' => 2]);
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
    $board->rankings('confirmed', 'week');
    $before = $board->version();

    $new = Kill::factory()->create(['destroyed_at' => now()]);
    expect($board->version())->toBe($before);

    $board->refresh();
    expect($board->version())->not->toBe($before)
        ->and($board->latest()['id'])->toBe($new->id)
        ->and($board->rankings('confirmed', 'week')['pilots'])->toHaveCount(1);
});

it('shows a new kill after a few seconds even when nobody calls refresh', function () {
    $board = app(Board::class);
    expect($board->latest())->toBeNull();
    $kill = Kill::factory()->create();

    $this->travel(16)->seconds();

    expect($board->latest()['id'])->toBe($kill->id);
});

it('has a new version when something the first page shows has changed, and not for another report', function (Closure $change, bool $isNew) {
    $kill = Kill::factory()->unconfirmed()->create(['victim_id' => null]);
    // A newer one, so that the kill is not the newest.
    Kill::factory()->create(['destroyed_at' => now()]);
    $board = app(Board::class);
    $before = $board->version();

    $change($kill);
    $board->refresh();

    expect($board->version() !== $before)->toBe($isNew);
})->with([
    'nothing' => [fn () => null, false],
    'a bystander reported it too' => [fn (Kill $kill) => $kill->update(['reports_count' => 2]), false],
    'it was confirmed' => [fn (Kill $kill) => $kill->update(['standing' => KillStanding::Counted]), true],
    'it is suspicious' => [fn (Kill $kill) => $kill->update(['suspicion' => KillStanding::TooMany]), true],
    'its victim got a name' => [fn (Kill $kill) => $kill->update(['victim_id' => Player::factory()->create()->id]), true],
    'it left the board' => [fn (Kill $kill) => $kill->update(['standing' => KillStanding::AtControls]), true],
]);

it('serves an old ranking at once and rebuilds it after the response', function () {
    Kill::factory()->create();
    $this->get('/leaderboards?kills=confirmed')->assertInertia(fn (AssertableInertia $page) => $page->has('pilots', 1));
    Kill::factory()->create();

    $this->travel(61)->seconds();

    $this->get('/leaderboards?kills=confirmed')->assertInertia(fn (AssertableInertia $page) => $page->has('pilots', 1));
    $this->get('/leaderboards?kills=confirmed')->assertInertia(fn (AssertableInertia $page) => $page->has('pilots', 2));
});

it('counts a ship that was just lost for its organization when the rankings are rebuilt, not at once', function () {
    $pilot = Player::factory()->for(Organization::factory())->create();
    Kill::factory()->create(['victim_id' => $pilot->id]);
    $lost = fn (): array => array_column($this->get('/leaderboards?kills=confirmed')->inertiaProps('organizationLosses'), 'losses');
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
        $fresh = [app(Board::class)->rankings('confirmed', 'week'), app(Board::class)->latest()];
        DB::enableQueryLog();
        $stored = [app(Board::class)->rankings('confirmed', 'week'), app(Board::class)->latest()];

        expect($stored)->toBe($fresh)->and(DB::getQueryLog())->toBe([]);
    } finally {
        File::deleteDirectory($folder);
    }
});

it('waits for another visitor who is already building the feed, but not forever', function () {
    Kill::factory()->create();
    $lock = Cache::store('array')->lock('board.2.front.lock', 60);
    $lock->get();

    expect(app(Board::class)->latest())->not->toBeNull();
    $lock->release();
});
