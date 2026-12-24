<?php

use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Jobs\RefreshPlayerProfile;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\Player;
use App\Models\PlayerGameId;
use App\Models\Ship;
use App\Models\User;
use App\Services\Board;
use App\Services\Kills\Moderation;
use App\Services\Kills\Pilots;
use App\Services\Terms;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

/*
| Three made-up pilots: Vex shoots, Maru loses the ship, Orrin watches.
*/
const VEX = ['name' => 'Sample_Vex', 'game_id' => '100000000001'];
const MARU = ['name' => 'Test-Maru', 'game_id' => '100000000002'];
const ORRIN = ['name' => 'Example_Orrin', 'game_id' => '100000000003'];

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo('2026-12-03 09:09:06');
});

/**
 * Vex destroys Maru's Mantis, unless told otherwise.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function destroyed(array $changes = [], string $environment = 'LIVE'): array
{
    $kill = [
        'destroyed_at' => '2026-12-03T09:00:00.065Z',
        'vehicle_id' => '900000000103',
        'vehicle_class' => 'RSI_Mantis',
        'owner_id' => MARU['game_id'],
        'killer' => VEX,
        'reason' => 'Combat',
        'pilot_ship_class' => null,
        'place' => null,
        ...$changes,
    ];

    return ['key' => hash('sha256', "{$environment}|{$kill['vehicle_id']}|{$kill['destroyed_at']}"), ...$kill];
}

/**
 * @return array<string, mixed>
 */
function near(string $body): array
{
    return ['source' => 'log', 'body' => $body, 'station' => null, 'station_name' => null, 'at_station' => false, 'jurisdiction' => null];
}

/**
 * @param  array{name: string, game_id: string}  $pilot
 * @param  array<string, mixed>|list<array<string, mixed>>  $kills
 * @param  array<string, mixed>  $changes  to the body of the request
 */
function reportKills(User $user, array $pilot, array $kills, array $changes = []): TestResponse
{
    $token = $user->createToken('Test-PC', ['report-kills'])->plainTextToken;
    app('auth')->forgetGuards();

    return test()->withToken($token)->postJson('/api/app/v1/kills', [
        'app_version' => '1.0.0',
        'environment' => 'LIVE',
        'game_version' => '4.10.3',
        'pilot' => $pilot,
        'kills' => array_is_list($kills) ? $kills : [$kills],
        ...$changes,
    ]);
}

it('takes no kill from an account that has not agreed to the terms of use', function (?string $earlier): void {
    $user = User::factory()->hasNotAgreed($earlier)->create();

    reportKills($user, VEX, destroyed())->assertForbidden()->assertJson(['error' => 'terms_required']);
    expect(KillReport::query()->count())->toBe(0)->and(Player::query()->count())->toBe(0);

    $user->forceFill(['terms_version' => Terms::version()])->save();
    reportKills($user, VEX, destroyed())->assertOk()->assertJsonPath('results.0.status', 'recorded');
})->with(['never' => [null], 'only to earlier ones' => ['2026-01-01']]);

it('records a kill', function (): void {
    $user = User::factory()->create();

    $response = reportKills($user, VEX, destroyed(['pilot_ship_class' => 'AEGS_Gladius', 'place' => near('Stanton_2b_Daymar')]))->assertOk();

    $kill = Kill::query()->sole();

    $response->assertExactJson(['results' => [[
        'key' => destroyed()['key'],
        'status' => 'recorded',
        'kill_url' => route('kills.show', $kill->id),
        'message' => null,
    ]]]);

    expect($kill)
        ->environment->toBe('LIVE')
        ->vehicle_id->toBe('900000000103')
        ->reason->toBe('Combat')
        ->victim_game_id->toBe(MARU['game_id'])
        ->victim_id->toBeNull()
        ->system->toBe('Stanton')
        ->place->toBe('Daymar')
        ->place_source->toBe('log')
        ->game_version->toBe('4.10.3')
        ->reports_count->toBe(1)
        ->standing->toBe(KillStanding::Unconfirmed)
        ->and($kill->destroyed_at->format('Y-m-d H:i:s.v'))->toBe('2026-12-03 09:00:00.065')
        ->and($kill->killer)->name->toBe('Sample_Vex')->user_id->toBe($user->id)
        ->and($kill->ship->class_name)->toBe('RSI_Mantis')
        ->and($kill->killerShip->class_name)->toBe('AEGS_Gladius')
        ->and(KillReport::query()->sole())->role->toBe(ReporterRole::Killer)->user_id->toBe($user->id)
        ->and(KillReport::query()->sole()->payload['vehicle_class'])->toBe('RSI_Mantis');
});

it('counts a self-destruct as a kill when the game credits somebody who shot', function (): void {
    reportKills(User::factory()->create(), VEX, destroyed(['reason' => 'SelfDestruct']))->assertJsonPath('results.0.status', 'recorded');

    expect(Kill::query()->sole())->killer->name->toBe('Sample_Vex');
});

it('leaves out a ship that nobody else destroyed', function (string $reason, array $reporter): void {
    $ownDoing = destroyed(['killer' => MARU, 'reason' => $reason, 'pilot_ship_class' => 'RSI_Mantis']);

    reportKills(User::factory()->create(), $reporter, $ownDoing)
        ->assertOk()
        ->assertJson(['results' => [['status' => 'ignored', 'kill_url' => null]]])
        ->assertJsonPath('results.0.message', 'Nobody else destroyed this ship, so it is not on the board.');

    expect(Kill::query()->count())->toBe(0)->and(KillReport::query()->count())->toBe(0);
})->with([
    'a self-destruct, told by the owner' => ['SelfDestruct', MARU],
    'a crash, told by the owner' => ['Collision', MARU],
    'a self-destruct, told by a witness' => ['SelfDestruct', ORRIN],
]);

it('says why it leaves a kill out in the language of the app', function (string $language, string $message): void {
    $this->withHeader('Accept-Language', $language);

    reportKills(User::factory()->create(), VEX, destroyed(['owner_id' => '0']))
        ->assertOk()
        ->assertJsonPath('results.0.message', $message);
})->with([
    'German' => ['de', 'Dieses Schiff hat niemandem gehört.'],
    'traditional Chinese' => ['zh-TW', '這艘船艦不屬於任何人。'],
    'an app from before it had languages' => ['', 'This ship belonged to nobody.'],
]);

it('ignores what does not belong on the board', function (array $changes): void {
    reportKills(User::factory()->create(), VEX, destroyed($changes))
        ->assertOk()
        ->assertJson(['results' => [['status' => 'ignored', 'kill_url' => null]]])
        ->assertJsonPath('results.0.message', fn (string $message): bool => $message !== '');

    expect(Kill::query()->count())->toBe(0)->and(KillReport::query()->count())->toBe(0);
})->with([
    'a ship of nobody' => [['owner_id' => '0']],
    'an NPC killer' => [['killer' => ['name' => 'PU_Pilots-Human-Sample', 'game_id' => '900000000001']]],
    'no killer' => [['killer' => ['name' => 'none', 'game_id' => '0']]],
    'a killer without a number' => [['killer' => ['name' => 'Sample_Vex', 'game_id' => '0']]],
    'too old' => [['destroyed_at' => '2026-11-19T09:09:05.999Z']],
    'in the future' => [['destroyed_at' => '2026-12-03T09:14:06.001Z']],
]);

it('does not take a ship the game removed itself, and takes the rest of the report', function (): void {
    $response = reportKills(User::factory()->create(), VEX, [
        destroyed(['reason' => 'GameRules']),
        destroyed(['vehicle_id' => '900000000200', 'vehicle_class' => 'RSI_Mantis_Unmanned_Salvage']),
        destroyed(['vehicle_id' => '900000000300']),
    ])->assertOk();

    expect($response->json('results.*.status'))->toBe(['ignored', 'ignored', 'recorded'])
        ->and($response->json('results.*.message'))->toBe([
            'The game removed this ship itself, so nobody destroyed it.', 'The game removed this ship itself, so nobody destroyed it.', null,
        ])
        ->and($response->json('results.0.kill_url'))->toBeNull()
        ->and(Kill::query()->sole()->vehicle_id)->toBe('900000000300')
        ->and(KillReport::query()->count())->toBe(1);
});

it('accepts the oldest and the newest time that is allowed', function (string $time): void {
    reportKills(User::factory()->create(), VEX, destroyed(['destroyed_at' => $time]))->assertJsonPath('results.0.status', 'recorded');
})->with(['2026-11-19T09:09:06.001Z', '2026-12-03T09:14:06.000Z']);

it('answers the same report again without counting it twice', function (): void {
    $user = User::factory()->create();

    $first = reportKills($user, VEX, destroyed())->json('results.0.kill_url');
    reportKills($user, VEX, destroyed())->assertOk()->assertJson(['results' => [['status' => 'duplicate', 'kill_url' => $first]]]);

    // The same explosion under another key, as after a reinstall with a corrected clock.
    reportKills($user, VEX, destroyed(['destroyed_at' => '2026-12-03T09:00:06.000Z']))->assertJsonPath('results.0.status', 'duplicate');

    // Still known when it is too old to be accepted.
    $this->travel(20)->days();
    reportKills($user, VEX, destroyed())->assertJsonPath('results.0.status', 'duplicate');

    expect(Kill::query()->sole()->reports_count)->toBe(1)->and(KillReport::query()->count())->toBe(1);
});

it('merges what the killer, the victim and a witness saw', function (array $order): void {
    $reports = [
        'witness' => [ORRIN, destroyed(['destroyed_at' => '2026-12-03T09:00:36.000Z', 'pilot_ship_class' => 'MISC_Prospector', 'place' => near('Stanton_2c_Yela')])],
        'killer' => [VEX, destroyed(['pilot_ship_class' => 'AEGS_Gladius', 'place' => near('Stanton_2a_Cellin')])],
        'victim' => [MARU, destroyed(['destroyed_at' => '2026-12-03T08:59:46.000Z', 'pilot_ship_class' => 'RSI_Mantis', 'place' => near('Stanton_2b_Daymar')])],
    ];

    foreach ($order as $index => $who) {
        reportKills(User::factory()->create(), ...$reports[$who])->assertOk()
            ->assertJsonPath('results.0.status', $index === 0 ? 'recorded' : 'confirmed');
    }

    $kill = Kill::query()->sole();

    expect($kill)
        ->killer->name->toBe('Sample_Vex')
        ->victim->name->toBe('Test-Maru')
        ->killerShip->class_name->toBe('AEGS_Gladius')
        ->place->toBe('Daymar')
        ->reports_count->toBe(3)
        ->standing->toBe(KillStanding::Counted)
        ->and($kill->reports()->pluck('role')->sortBy('value')->values()->all())
        ->toBe([ReporterRole::Killer, ReporterRole::Victim, ReporterRole::Witness]);
})->with([
    [['witness', 'killer', 'victim']], [['witness', 'victim', 'killer']], [['killer', 'witness', 'victim']],
    [['killer', 'victim', 'witness']], [['victim', 'witness', 'killer']], [['victim', 'killer', 'witness']],
]);

it('counts a kill once the app of the killer and the app of the victim have both sent it', function (array $first, array $second): void {
    reportKills(User::factory()->create(), $first, destroyed());

    expect(Kill::query()->sole())->standing->toBe(KillStanding::Unconfirmed);

    reportKills(User::factory()->create(), $second, destroyed());

    expect(Kill::query()->sole())->standing->toBe(KillStanding::Counted);
})->with(['the killer first' => [VEX, MARU], 'the victim first' => [MARU, VEX]]);

it('does not count a kill on the word of bystanders', function (array $side): void {
    reportKills(User::factory()->create(), $side, destroyed());
    reportKills(User::factory()->create(), ORRIN, destroyed());
    reportKills(User::factory()->create(), ['name' => 'Quiet_Watcher', 'game_id' => '100000000005'], destroyed());

    expect(Kill::query()->sole())->reports_count->toBe(3)->standing->toBe(KillStanding::Unconfirmed);
})->with(['beside the killer' => [VEX], 'beside the victim' => [MARU]]);

it('does not count a kill the two apps tell differently', function (array $pilot, array $changes): void {
    reportKills(User::factory()->create(), VEX, destroyed());
    reportKills(User::factory()->create(), $pilot, destroyed($changes));

    expect(Kill::query()->sole())
        ->killer->name->toBe('Sample_Vex')
        ->victim_game_id->toBe(MARU['game_id'])
        ->reports_count->toBe(2)
        ->standing->toBe(KillStanding::Unconfirmed);
})->with([
    'another killer' => [MARU, ['killer' => ['name' => 'Another_Pilot', 'game_id' => '100000000004']]],
    'another owner' => [ORRIN, ['owner_id' => ORRIN['game_id']]],
]);

it('does not let one account be the killer and the victim', function (): void {
    $user = User::factory()->create();

    reportKills($user, VEX, destroyed());
    reportKills($user, MARU, destroyed())->assertJsonPath('results.0.status', 'duplicate');

    expect(Kill::query()->sole())->reports_count->toBe(1)->standing->toBe(KillStanding::Unconfirmed);
});

it('does not let one person confirm a kill by deleting the account in between', function (): void {
    $user = User::factory()->create();
    reportKills($user, VEX, destroyed());
    $this->actingAs($user, 'web')->delete('/account')->assertRedirect();

    reportKills(User::factory()->create(['discord_id' => $user->discord_id]), MARU, destroyed());

    expect(Kill::query()->sole())->reports_count->toBe(2)->standing->toBe(KillStanding::Unconfirmed);
});

it('keeps a kill confirmed when an account that confirmed it is deleted, and lets nobody vote again and again', function (): void {
    [$vex, $maru, $stranger] = User::factory(3)->create()->all();
    confirmedKill($vex, $maru, '900000000103', '2026-12-03T09:00:00.065Z');
    $this->actingAs($vex, 'web')->delete('/account')->assertRedirect();

    // The stranger says it was somebody else, deletes the account, signs in again and says it once more.
    foreach (range(1, 3) as $round) {
        reportKills($stranger, ORRIN, destroyed(['killer' => ['name' => 'Another_Pilot', 'game_id' => '100000000004']]))->assertJsonPath('results.0.status', 'confirmed');
        $this->actingAs($stranger, 'web')->delete('/account')->assertRedirect();
        $stranger = User::factory()->create(['discord_id' => $stranger->discord_id]);
    }

    expect(Kill::query()->sole())->reports_count->toBe(5)->standing->toBe(KillStanding::Counted)->killer->name->toBe('Sample_Vex');
});

it('goes by what most accounts say when no pilot of the kill was known before', function (): void {
    reportKills(User::factory()->create(), ORRIN, destroyed(['killer' => ['name' => 'Wrong_Pilot', 'game_id' => '100000000004']]));
    reportKills(User::factory()->create(), ['name' => 'Quiet_Watcher', 'game_id' => '100000000005'], destroyed());

    // One says one thing and one another: the earlier report stays.
    expect(Kill::query()->sole())->killer->name->toBe('Wrong_Pilot');

    reportKills(User::factory()->create(), ['name' => 'Third_Watcher', 'game_id' => '100000000006'], destroyed());

    expect(Kill::query()->sole())->killer->name->toBe('Sample_Vex')->reports_count->toBe(3);
});

/**
 * Vex destroys a ship of Maru's, and the apps of both send it.
 */
function confirmedKill(User $vex, User $maru, string $vehicleId, string $destroyedAt): void
{
    $kill = destroyed(['vehicle_id' => $vehicleId, 'destroyed_at' => $destroyedAt]);

    reportKills($vex, VEX, $kill)->assertOk();
    reportKills($maru, MARU, $kill)->assertOk();
}

/**
 * @return list<KillStanding> the earliest kill first
 */
function standings(): array
{
    return Kill::query()->orderBy('destroyed_at')->get()->pluck('standing')->all();
}

it('takes a kill off the leaderboards when it is one too many of the same victim', function (): void {
    config(['killboard.counting.most_of_one_victim_in_a_day' => 2]);
    [$vex, $maru] = User::factory(2)->create()->all();

    confirmedKill($vex, $maru, '900000000201', '2026-12-03T06:00:00.000Z');
    confirmedKill($vex, $maru, '900000000202', '2026-12-03T07:00:00.000Z');
    confirmedKill($vex, $maru, '900000000203', '2026-12-03T08:00:00.000Z');

    expect(standings())->toBe([KillStanding::Counted, KillStanding::Counted, KillStanding::SameVictim]);

    // A day after the first two, there is room again.
    $this->travelTo('2026-12-04 09:00:00');
    confirmedKill($vex, $maru, '900000000204', '2026-12-04T07:30:00.000Z');

    expect(standings())->toBe([KillStanding::Counted, KillStanding::Counted, KillStanding::SameVictim, KillStanding::Counted]);
});

it('judges the kills after it again when a kill arrives late', function (): void {
    config(['killboard.counting.most_of_one_victim_in_a_day' => 2]);
    [$vex, $maru] = User::factory(2)->create()->all();

    confirmedKill($vex, $maru, '900000000202', '2026-12-03T07:00:00.000Z');
    confirmedKill($vex, $maru, '900000000203', '2026-12-03T08:00:00.000Z');

    expect(standings())->toBe([KillStanding::Counted, KillStanding::Counted]);

    confirmedKill($vex, $maru, '900000000201', '2026-12-03T06:00:00.000Z');

    expect(standings())->toBe([KillStanding::Counted, KillStanding::Counted, KillStanding::SameVictim]);
});

it('takes a confirmed kill that is one too many off the leaderboards', function (string $limit, array $times): void {
    config(['killboard.counting.most_of_one_victim_in_a_day' => 99, "killboard.counting.{$limit}" => 2]);
    [$vex, $maru] = User::factory(2)->create()->all();

    foreach ($times as $index => $time) {
        confirmedKill($vex, $maru, "90000000020{$index}", "{$time}.000Z");
    }

    // The third is one too many. The fourth comes when the others are long enough ago.
    expect(standings())->toBe([KillStanding::Counted, KillStanding::Counted, KillStanding::TooMany, KillStanding::Counted]);
})->with([
    'within ten minutes' => ['most_in_ten_minutes', ['2026-12-03T08:40:00', '2026-12-03T08:44:00', '2026-12-03T08:48:00', '2026-12-03T08:59:00']],
    'within a day' => ['most_in_a_day', ['2026-12-01T10:00:00', '2026-12-01T20:00:00', '2026-12-02T08:00:00', '2026-12-03T09:00:00']],
]);

/**
 * Whether each kill is suspicious, the earliest first.
 *
 * @return list<bool>
 */
function suspicions(): array
{
    return Kill::query()->orderBy('destroyed_at')->get()->map(fn (Kill $kill): bool => $kill->isSuspicious())->all();
}

/**
 * Vex destroys a ship of Maru's, told by "both sides", by "the killer" alone, or by "others" alone.
 *
 * @param  array<string, User>  $users  by the names of the pilots
 * @param  array<string, mixed>  $changes
 */
function killToldBy(string $side, array $users, string $vehicleId, string $destroyedAt, array $changes = []): void
{
    $kill = destroyed(['vehicle_id' => $vehicleId, 'destroyed_at' => $destroyedAt, ...$changes]);

    foreach (['both sides' => [VEX, MARU], 'the killer' => [VEX], 'others' => [ORRIN]][$side] as $pilot) {
        reportKills($users[$pilot['name']], $pilot, $kill)->assertOk();
    }
}

/**
 * @return array<string, User>
 */
function usersOfThePilots(): array
{
    return array_combine([VEX['name'], MARU['name'], ORRIN['name']], User::factory(3)->create()->all());
}

it('judges a kill by those that are told at least as well, and by no others', function (string $earlier, string $later, bool $isSuspicious): void {
    config(['killboard.counting.most_in_a_day' => 1]);
    $users = usersOfThePilots();

    // In both orders of arrival, because a kill that arrives late has those after it judged again.
    killToldBy($earlier, $users, '900000000201', '2026-12-01T06:00:00.000Z');
    killToldBy($later, $users, '900000000202', '2026-12-01T07:00:00.000Z');
    killToldBy($later, $users, '900000000204', '2026-12-03T07:00:00.000Z');
    killToldBy($earlier, $users, '900000000203', '2026-12-03T06:00:00.000Z');

    expect(suspicions())->toBe([false, $isSuspicious, false, $isSuspicious])
        // Of an unconfirmed kill the standing goes on saying just that.
        ->and(array_map(fn (KillStanding $standing): bool => $standing->isConfirmed(), standings()))
        ->toBe([$earlier === 'both sides', $later === 'both sides', $earlier === 'both sides', $later === 'both sides']);
})->with([
    ['both sides', 'both sides', true], ['both sides', 'the killer', true], ['both sides', 'others', true],
    ['the killer', 'both sides', false], ['the killer', 'the killer', true], ['the killer', 'others', true],
    ['others', 'both sides', false], ['others', 'the killer', false], ['others', 'others', true],
]);

it('holds unconfirmed kills to every limit', function (string $limit, array $times): void {
    config(['killboard.counting' => ['most_of_one_victim_in_a_day' => 99, 'most_in_ten_minutes' => 99, 'most_in_a_day' => 99, $limit => 2]]);
    $vex = User::factory()->create();

    foreach ($times as $index => $time) {
        // The app hears nothing of it.
        reportKills($vex, VEX, destroyed(['vehicle_id' => "90000000020{$index}", 'destroyed_at' => "{$time}.000Z"]))
            ->assertJsonPath('results.0.status', 'recorded')->assertJsonPath('results.0.message', null);
    }

    // The third is one too many. The fourth comes when the others are long enough ago.
    expect(suspicions())->toBe([false, false, true, false])
        ->and(array_unique(standings(), SORT_REGULAR))->toBe([KillStanding::Unconfirmed]);
})->with([
    'the first' => ['most_in_ten_minutes', ['2026-12-03T08:40:00', '2026-12-03T08:44:00', '2026-12-03T08:48:00', '2026-12-03T08:59:00']],
    'the second' => ['most_in_a_day', ['2026-12-01T10:00:00', '2026-12-01T20:00:00', '2026-12-02T08:00:00', '2026-12-03T09:00:00']],
    'the third' => ['most_of_one_victim_in_a_day', ['2026-12-01T10:00:00', '2026-12-01T20:00:00', '2026-12-02T08:00:00', '2026-12-03T09:00:00']],
]);

it('clears a kill of suspicion once it is confirmed, and judges the weaker ones after it again', function (): void {
    config(['killboard.counting.most_in_a_day' => 1]);
    $users = usersOfThePilots();
    killToldBy('the killer', $users, '900000000201', '2026-12-03T06:00:00.000Z');
    killToldBy('the killer', $users, '900000000202', '2026-12-03T07:00:00.000Z');

    expect(suspicions())->toBe([false, true]);

    // The app of the victim is late with both.
    reportKills($users['Test-Maru'], MARU, destroyed(['vehicle_id' => '900000000202', 'destroyed_at' => '2026-12-03T07:00:00.000Z']));

    expect(standings())->toBe([KillStanding::Unconfirmed, KillStanding::Counted])->and(suspicions())->toBe([false, false]);

    reportKills($users['Test-Maru'], MARU, destroyed(['vehicle_id' => '900000000201', 'destroyed_at' => '2026-12-03T06:00:00.000Z']));

    expect(standings())->toBe([KillStanding::Counted, KillStanding::TooMany]);
});

it('judges a kill better told once the app of its killer has reported it too', function (): void {
    config(['killboard.counting.most_in_a_day' => 1]);
    $users = usersOfThePilots();
    killToldBy('others', $users, '900000000201', '2026-12-03T06:00:00.000Z');
    killToldBy('others', $users, '900000000202', '2026-12-03T07:00:00.000Z');

    expect(suspicions())->toBe([false, true]);

    killToldBy('the killer', $users, '900000000202', '2026-12-03T07:00:00.000Z');

    expect(suspicions())->toBe([false, false]);
});

it('lets no stranger make the kills of a pilot suspicious, and catches what the stranger made up', function (array $killer): void {
    config(['killboard.counting.most_in_a_day' => 2]);
    [$vex, $maru, $stranger] = User::factory(3)->create()->all();

    // Different ships of different owners, all before the kills of Vex.
    foreach (range(1, 4) as $number) {
        reportKills($stranger, ORRIN, destroyed([
            'vehicle_id' => "90000000020{$number}", 'owner_id' => "10000000090{$number}", 'killer' => $killer, 'destroyed_at' => "2026-12-03T06:0{$number}:00.000Z",
        ]))->assertOk();
    }
    reportKills($vex, VEX, destroyed(['vehicle_id' => '900000000301', 'destroyed_at' => '2026-12-03T07:00:00.000Z']));
    confirmedKill($vex, $maru, '900000000302', '2026-12-03T08:00:00.000Z');

    expect(suspicions())->toBe([false, false, true, true, false, false]);
})->with(['in the name of the pilot' => [VEX], 'in a name that does not exist' => [['name' => 'Invented_Pilot', 'game_id' => '100000000077']]]);

it('takes nothing a stranger reported in the name of a pilot for the pilot\'s own word once the pilot has it', function (): void {
    config(['killboard.counting.most_in_a_day' => 2]);
    [$stranger, $vex] = User::factory(2)->create()->all();

    // The stranger came first and used the name, until its owner proved it to be theirs.
    foreach (range(1, 3) as $number) {
        reportKills($stranger, VEX, destroyed(['vehicle_id' => "90000000020{$number}", 'destroyed_at' => "2026-12-03T06:0{$number}:00.000Z"]))->assertOk();
    }
    app(Pilots::class)->award($vex, 'Sample_Vex');
    reportKills($vex, VEX, destroyed(['vehicle_id' => '900000000301', 'destroyed_at' => '2026-12-03T07:00:00.000Z']))->assertOk();

    expect(suspicions())->toBe([false, false, true, false]);
});

it('gives a pilot no fresh start for deleting the account', function (): void {
    config(['killboard.counting.most_in_a_day' => 1]);
    [$before, $after] = User::factory(2)->create()->all();
    reportKills($before, VEX, destroyed(['vehicle_id' => '900000000201', 'destroyed_at' => '2026-12-03T06:00:00.000Z']))->assertOk();
    $before->delete();
    reportKills($after, VEX, destroyed(['vehicle_id' => '900000000202', 'destroyed_at' => '2026-12-03T07:00:00.000Z']))->assertOk();

    expect(suspicions())->toBe([false, true]);
});

it('judges the kills of a pilot again when an earlier one turns out to be another pilot\'s', function (): void {
    config(['killboard.counting.most_in_a_day' => 1]);
    $users = usersOfThePilots();
    Player::factory()->for($users['Test-Maru'])->verified()->create(['name' => 'Test-Maru']);
    killToldBy('others', $users, '900000000201', '2026-12-03T06:00:00.000Z');
    killToldBy('others', $users, '900000000202', '2026-12-03T07:00:00.000Z');

    expect(suspicions())->toBe([false, true]);

    reportKills($users['Test-Maru'], MARU, destroyed(['vehicle_id' => '900000000201', 'destroyed_at' => '2026-12-03T06:00:00.000Z', 'killer' => ['name' => 'Another_Pilot', 'game_id' => '100000000004']]));

    expect(suspicions())->toBe([false, false]);
});

it('counts the kills on both live servers together, and those on a test server by themselves', function (): void {
    config(['killboard.counting.most_in_a_day' => 1]);
    $vex = User::factory()->create();

    foreach (['LIVE', 'HOTFIX', 'PTU'] as $index => $server) {
        reportKills($vex, VEX, destroyed(['vehicle_id' => "90000000020{$index}", 'destroyed_at' => "2026-12-03T0{$index}:00:00.000Z"], $server), ['environment' => $server])->assertOk();
    }

    expect(suspicions())->toBe([false, true, false]);
});

it('leaves kills that are not confirmed out of the reckoning', function (): void {
    config(['killboard.counting.most_of_one_victim_in_a_day' => 1]);
    [$vex, $maru] = User::factory(2)->create()->all();

    reportKills($vex, VEX, destroyed(['vehicle_id' => '900000000201', 'destroyed_at' => '2026-12-03T06:00:00.000Z']));
    confirmedKill($vex, $maru, '900000000202', '2026-12-03T07:00:00.000Z');

    expect(standings())->toBe([KillStanding::Unconfirmed, KillStanding::Counted]);
});

/**
 * Vex boards Maru's ship, starts its self-destruct and leaves: the game credits Vex, and only Vex's app knows better.
 *
 * @return array<string, mixed>
 */
function blownUpAtItsControls(): array
{
    return destroyed(['reason' => 'SelfDestruct', 'at_controls' => true]);
}

it('keeps a ship off the board when the app of the pilot credited with it says they had just been at its controls', function (): void {
    reportKills(User::factory()->create(), VEX, blownUpAtItsControls())->assertOk()->assertExactJson(['results' => [[
        'key' => destroyed()['key'],
        'status' => 'ignored',
        'kill_url' => null,
        'message' => 'The pilot credited with this ship had just been at its controls, so it is not on the board.',
    ]]]);

    expect(Kill::query()->sole())->standing->toBe(KillStanding::AtControls)->killer->name->toBe('Sample_Vex')
        ->and(KillReport::query()->sole()->payload['at_controls'])->toBeTrue()
        ->and(app(Board::class)->latest())->toBeNull();
});

it('believes nobody but the pilot the game credits about the controls', function (array $pilot): void {
    $kill = fn (): Kill => Kill::query()->sole();

    reportKills(User::factory()->create(), $pilot, blownUpAtItsControls())->assertOk()->assertJson(['results' => [[
        'status' => 'recorded', 'kill_url' => route('kills.show', $kill()->id), 'message' => null,
    ]]]);

    expect($kill()->standing)->toBe(KillStanding::Unconfirmed)
        ->and(KillReport::query()->sole()->payload)->not->toHaveKey('at_controls')
        ->and(app(Board::class)->latest()['id'])->toBe($kill()->id);
})->with(['the owner of the ship' => [MARU], 'a bystander' => [ORRIN]]);

it('does not let a stranger who claims the number of the killer take a kill off the board', function (): void {
    [$vex, $maru, $stranger] = User::factory(3)->create()->all();
    confirmedKill($vex, $maru, '900000000103', '2026-12-03T09:00:00.065Z');

    $asVex = ['name' => 'Example_Orrin', 'game_id' => VEX['game_id']];

    reportKills($stranger, $asVex, blownUpAtItsControls())->assertConflict();

    // Even one who has shown that the other pilot is theirs is only a bystander with this number.
    Player::findByName('Sample_Vex')->update(['verified_at' => now()]);
    app(Pilots::class)->award($stranger, 'Example_Orrin');
    reportKills($stranger, $asVex, blownUpAtItsControls())->assertJsonPath('results.0.status', 'confirmed');

    expect(Kill::query()->sole())->standing->toBe(KillStanding::Counted)->killer->name->toBe('Sample_Vex');
});

it('keeps such a ship off the board in whatever order the apps report it', function (array $order): void {
    $said = ['Sample_Vex' => blownUpAtItsControls(), 'Test-Maru' => destroyed(['reason' => 'SelfDestruct']), 'Example_Orrin' => destroyed(['reason' => 'SelfDestruct'])];
    $users = [];

    foreach ($order as $pilot) {
        $users[$pilot['name']] = User::factory()->create();
        reportKills($users[$pilot['name']], $pilot, $said[$pilot['name']])->assertOk();
    }

    expect(Kill::query()->sole())->standing->toBe(KillStanding::AtControls)->reports_count->toBe(3)
        ->and(app(Board::class)->latest())->toBeNull();

    // Whoever asks again hears the same, and gets no address of a page that does not exist.
    foreach ($order as $pilot) {
        reportKills($users[$pilot['name']], $pilot, $said[$pilot['name']])
            ->assertJson(['results' => [['status' => 'ignored', 'kill_url' => null]]])
            ->assertJsonPath('results.0.message', 'The pilot credited with this ship had just been at its controls, so it is not on the board.');
    }

    expect(Kill::query()->sole())->standing->toBe(KillStanding::AtControls)->reports_count->toBe(3);
})->with([
    'the credited pilot first' => [[VEX, MARU, ORRIN]],
    'the owner first' => [[MARU, VEX, ORRIN]],
    'a bystander first, the credited pilot last' => [[ORRIN, MARU, VEX]],
]);

it('answers the owner that the ship is not on the board once the credited pilot has said so', function (): void {
    reportKills(User::factory()->create(), VEX, blownUpAtItsControls());

    reportKills(User::factory()->create(), MARU, destroyed(['reason' => 'SelfDestruct']))->assertOk()->assertExactJson(['results' => [[
        'key' => destroyed()['key'],
        'status' => 'ignored',
        'kill_url' => null,
        'message' => 'The pilot credited with this ship had just been at its controls, so it is not on the board.',
    ]]]);

    expect(standings())->toBe([KillStanding::AtControls]);
});

it('takes a counted kill off the board when the app of its killer says afterwards that they had been at the controls', function (array $changes): void {
    [$vex, $maru] = User::factory(2)->create()->all();
    confirmedKill($vex, $maru, '900000000103', '2026-12-03T09:00:00.065Z');

    expect(standings())->toBe([KillStanding::Counted]);

    reportKills($vex, VEX, destroyed(['at_controls' => true, ...$changes]))->assertJson(['results' => [['status' => 'ignored', 'kill_url' => null]]]);

    expect(standings())->toBe([KillStanding::AtControls])
        ->and(KillReport::query()->count())->toBe(2)
        ->and(app(Board::class)->latest())->toBeNull();
})->with([
    'the same report again, from an app that has learned of it' => [[]],
    'the same explosion with a slightly different time' => [['destroyed_at' => '2026-12-03T09:00:01.000Z']],
]);

it('does not reckon a ship blown up from its own controls among the kills of its pilot, and never judges it again', function (): void {
    config(['killboard.counting.most_of_one_victim_in_a_day' => 1]);
    [$vex, $maru] = User::factory(2)->create()->all();
    $boarded = destroyed(['vehicle_id' => '900000000202', 'destroyed_at' => '2026-12-03T07:00:00.000Z']);

    reportKills($vex, VEX, [...$boarded, 'at_controls' => true]);
    reportKills($maru, MARU, $boarded);
    confirmedKill($vex, $maru, '900000000203', '2026-12-03T08:00:00.000Z');

    // Were the boarded ship a kill, the one after it would be one too many of this victim.
    expect(standings())->toBe([KillStanding::AtControls, KillStanding::Counted]);

    // A kill that arrives late has everything after it judged again.
    confirmedKill($vex, $maru, '900000000201', '2026-12-03T06:00:00.000Z');

    expect(standings())->toBe([KillStanding::Counted, KillStanding::AtControls, KillStanding::SameVictim]);
});

it('counts the next kill again when the one before it turns out to be no kill', function (): void {
    config(['killboard.counting.most_of_one_victim_in_a_day' => 1]);
    [$vex, $maru] = User::factory(2)->create()->all();
    confirmedKill($vex, $maru, '900000000201', '2026-12-03T07:00:00.000Z');
    confirmedKill($vex, $maru, '900000000202', '2026-12-03T08:00:00.000Z');

    expect(standings())->toBe([KillStanding::Counted, KillStanding::SameVictim]);

    reportKills($vex, VEX, destroyed(['vehicle_id' => '900000000201', 'destroyed_at' => '2026-12-03T07:00:00.000Z', 'at_controls' => true]));

    expect(standings())->toBe([KillStanding::AtControls, KillStanding::Counted]);
});

it('does not let an app that names its own pilot as the killer take the kill of another pilot off the board', function (array $forger, array $forged, array $other, KillStanding $standing): void {
    $kill = fn (): Kill => Kill::query()->sole();

    // Alone, that report is all there is to go by.
    reportKills(User::factory()->create(), $forger, destroyed(['at_controls' => true, ...$forged]))->assertJsonPath('results.0.status', 'ignored');

    expect($kill()->standing)->toBe(KillStanding::AtControls);

    // Then the apps of the pilots who were there report what happened.
    reportKills(User::factory()->create(), VEX, destroyed())->assertJson(['results' => [[
        'status' => 'confirmed', 'kill_url' => route('kills.show', $kill()->id), 'message' => null,
    ]]]);
    reportKills(User::factory()->create(), $other, destroyed())->assertJsonPath('results.0.status', 'confirmed');

    expect($kill())->standing->toBe($standing)->killer->name->toBe('Sample_Vex')->victim_game_id->toBe(MARU['game_id'])->reports_count->toBe(3)
        ->and(app(Board::class)->latest()['id'])->toBe($kill()->id);
})->with([
    'a bystander who is first' => [ORRIN, ['killer' => ORRIN], MARU, KillStanding::Counted],
    'the owner, before the ship is even destroyed' => [
        MARU, ['killer' => MARU, 'owner_id' => '100000000099', 'destroyed_at' => '2026-12-03T08:52:00.000Z'], ORRIN, KillStanding::Unconfirmed,
    ],
]);

it('keeps a counted kill on the board when a third account says it destroyed the ship from its controls', function (?array $earlier, bool $isStored): void {
    [$vex, $maru, $orrin] = User::factory(3)->create()->all();
    confirmedKill($vex, $maru, '900000000103', '2026-12-03T09:00:00.065Z');

    if ($earlier !== null) {
        reportKills($orrin, ORRIN, destroyed($earlier))->assertJsonPath('results.0.status', 'confirmed');
    }

    reportKills($orrin, ORRIN, destroyed(['killer' => ORRIN, 'at_controls' => true]))->assertJson(['results' => [[
        'status' => $earlier === null ? 'confirmed' : 'duplicate', 'kill_url' => route('kills.show', Kill::query()->sole()->id),
    ]]]);

    // Only a report that credits its own pilot keeps what it says about the controls, and that is not this kill's story.
    expect(Kill::query()->sole())->standing->toBe(KillStanding::Counted)->killer->name->toBe('Sample_Vex')->reports_count->toBe(3)
        ->and(KillReport::query()->where('user_id', $orrin->id)->sole()->payload['at_controls'] ?? false)->toBe($isStored);
})->with([
    'in its first report' => [null, true],
    'after it reported the ship as its own kill' => [['killer' => ORRIN], true],
    'after it reported the ship as a bystander' => [[], false],
]);

it('keeps such a ship off the board when a third account claims it as its own kill afterwards', function (): void {
    reportKills(User::factory()->create(), VEX, blownUpAtItsControls());
    reportKills(User::factory()->create(), MARU, destroyed(['reason' => 'SelfDestruct']));

    reportKills(User::factory()->create(), ORRIN, destroyed(['killer' => ORRIN]))->assertJson(['results' => [['status' => 'ignored', 'kill_url' => null]]]);

    expect(Kill::query()->sole())->standing->toBe(KillStanding::AtControls)->killer->name->toBe('Sample_Vex')->reports_count->toBe(3);
});

it('puts a kill back on the board when the pilot it is credited to shows who they are and reports it as a kill', function (): void {
    reportKills(User::factory()->create(), MARU, destroyed());

    // Nobody uses the app as Vex yet, so anybody can, and can say that Vex had been at the controls.
    reportKills(User::factory()->create(), VEX, blownUpAtItsControls())->assertJsonPath('results.0.status', 'ignored');

    expect(standings())->toBe([KillStanding::AtControls]);

    $verified = User::factory()->create();
    app(Pilots::class)->award($verified, 'Sample_Vex');
    reportKills($verified, VEX, destroyed())->assertJson(['results' => [['status' => 'confirmed', 'kill_url' => route('kills.show', Kill::query()->sole()->id)]]]);

    expect(Kill::query()->sole())->standing->toBe(KillStanding::Counted)->killer->name->toBe('Sample_Vex')->reports_count->toBe(3);
});

it('finds the kill of a report it has had before when the clock of the PC was put right in between', function (): void {
    $user = User::factory()->create();
    $boarded = destroyed(['destroyed_at' => '2026-12-03T08:45:00.065Z', 'reason' => 'SelfDestruct']);

    // It is 09:09:06, but this PC thinks it is 08:54:06, so the kill is moved by a quarter of an hour.
    reportKills($user, VEX, $boarded, ['sent_at' => '2026-12-03T08:54:06.000Z'])->assertJsonPath('results.0.status', 'recorded');

    // The clock is right now, and the app has learned to tell of the controls: it sends the same explosion again.
    reportKills($user, VEX, [...$boarded, 'at_controls' => true], ['sent_at' => '2026-12-03T09:09:06.000Z'])->assertOk()->assertJson(['results' => [[
        'key' => $boarded['key'], 'status' => 'ignored', 'kill_url' => null,
    ]]]);

    expect(Kill::query()->sole())->standing->toBe(KillStanding::AtControls)
        ->and(Kill::query()->sole()->destroyed_at->format('Y-m-d H:i:s.v'))->toBe('2026-12-03 09:00:00.065')
        ->and(KillReport::query()->sole()->payload['at_controls'])->toBeTrue();
});

it('answers a key it has had before from what is stored when the report is about another ship now', function (): void {
    $user = User::factory()->create();
    reportKills($user, VEX, destroyed());

    // Each ship is worked on by one request at a time, so the kill of one ship is not changed by a report about another.
    reportKills($user, VEX, [...destroyed(['vehicle_id' => '900000000104', 'at_controls' => true]), 'key' => destroyed()['key']])
        ->assertJson(['results' => [['status' => 'duplicate', 'kill_url' => route('kills.show', Kill::query()->sole()->id)]]]);

    expect(Kill::query()->sole())->standing->toBe(KillStanding::Unconfirmed)->vehicle_id->toBe('900000000103');
});

it('takes a report that says nothing about the controls as before', function (array $changes): void {
    [$vex, $maru] = User::factory(2)->create()->all();

    reportKills($vex, VEX, destroyed($changes))->assertJsonPath('results.0.status', 'recorded');
    reportKills($maru, MARU, destroyed())->assertJson(['results' => [['status' => 'confirmed', 'kill_url' => route('kills.show', Kill::query()->sole()->id)]]]);

    expect(standings())->toBe([KillStanding::Counted])
        ->and(KillReport::query()->oldest('id')->first()->payload)->not->toHaveKey('at_controls');
})->with([
    'an app that does not know of it' => [[]],
    'no' => [['at_controls' => false]],
    'nothing' => [['at_controls' => null]],
]);

it('names the star system of a kill far from everything', function (): void {
    $farAway = ['source' => 'log', 'system' => 'Pyro', 'body' => null, 'station' => null, 'station_name' => null, 'at_station' => false, 'jurisdiction' => null];

    reportKills(User::factory()->create(), VEX, destroyed(['place' => $farAway]))->assertOk();
    expect(Kill::query()->sole())->system->toBe('Pyro')->place->toBeNull();

    reportKills(User::factory()->create(), ORRIN, destroyed(['place' => near('pyro3')]))->assertOk();
    expect(Kill::query()->sole())->system->toBe('Pyro')->place->toBe('Bloom');
});

it('never wipes what an earlier report knew', function (): void {
    reportKills(User::factory()->create(), ORRIN, destroyed(['place' => near('Stanton_2b_Daymar')]));
    reportKills(User::factory()->create(), MARU, destroyed(), ['game_version' => null]);

    expect(Kill::query()->sole())->place->toBe('Daymar')->system->toBe('Stanton')->game_version->toBe('4.10.3');
});

it('keeps apart what is not the same explosion', function (array $changes, string $environment): void {
    reportKills(User::factory()->create(), VEX, destroyed());
    reportKills(User::factory()->create(), ORRIN, destroyed($changes, $environment), ['environment' => $environment])
        ->assertJsonPath('results.0.status', 'recorded');

    expect(Kill::query()->count())->toBe(2);
})->with([
    'another ship' => [['vehicle_id' => '900000000104'], 'LIVE'],
    'another time' => [['destroyed_at' => '2026-12-03T08:49:06.000Z'], 'LIVE'],
    'another server' => [[], 'PTU'],
]);

it('keeps the first killer when reports disagree', function (array $first, array $second): void {
    reportKills(User::factory()->create(), $first, destroyed(['killer' => VEX]));
    reportKills(User::factory()->create(), $second, destroyed(['killer' => ['name' => 'Another_Pilot', 'game_id' => '100000000004']]))
        ->assertJsonPath('results.0.status', 'confirmed');

    expect(Kill::query()->sole())->killer->name->toBe('Sample_Vex')->reports_count->toBe(2);
})->with([
    'witness after killer' => [VEX, ORRIN],
    'witness after witness' => [['name' => 'Quiet_Watcher', 'game_id' => '100000000005'], ORRIN],
    'victim after killer' => [VEX, MARU],
    'killer after victim' => [MARU, ['name' => 'Another_Pilot', 'game_id' => '100000000004']],
]);

it('lets the victim or the killer correct a witness', function (array $pilot): void {
    $wrong = ['name' => 'Wrong_Pilot', 'game_id' => '100000000004'];
    $user = User::factory()->create();
    reportKills($user, $pilot, destroyed(['vehicle_id' => '900000000999', 'owner_id' => ORRIN['game_id']]));
    Kill::query()->delete();
    $this->travel(1)->minutes();

    reportKills(User::factory()->create(), ORRIN, destroyed(['killer' => $wrong, 'vehicle_class' => 'AEGS_Sabre', 'reason' => 'Unknown']));
    reportKills($user, $pilot, destroyed(['killer' => VEX, 'reason' => 'Combat']));

    expect(Kill::query()->sole())
        ->killer->name->toBe('Sample_Vex')
        ->reason->toBe('Combat')
        ->ship->class_name->toBe('RSI_Mantis')
        ->killer_ship_id->toBeNull();

    // From then on the correction stands.
    reportKills(User::factory()->create(), $wrong, destroyed(['killer' => $wrong, 'pilot_ship_class' => 'AEGS_Gladius']));

    expect(Kill::query()->sole())->killer->name->toBe('Sample_Vex')->killer_ship_id->toBeNull()->reports_count->toBe(3);
})->with(['victim' => [MARU], 'killer' => [VEX]]);

it('does not let a stranger who claims the number rewrite a kill', function (array $stolen, string $killer): void {
    reportKills(User::factory()->create(), ORRIN, destroyed());

    // Nobody uses the app as these pilots yet, and both numbers are in everybody's log.
    reportKills(User::factory()->create(), $stolen, destroyed(['killer' => ['name' => 'Wrong_Pilot', 'game_id' => VEX['game_id']]]));

    expect(Kill::query()->sole())->killer->name->toBe('Sample_Vex')->reports_count->toBe(2);

    // One who showed who they are is believed.
    $verified = User::factory()->create();
    app(Pilots::class)->award($verified, $killer);
    reportKills($verified, ['name' => $killer, 'game_id' => VEX['game_id']], destroyed(['killer' => ['name' => $killer, 'game_id' => VEX['game_id']]]));

    expect(Kill::query()->sole())->killer->name->toBe($killer)->reports_count->toBe(3);
})->with([
    'as the killer' => [['name' => 'Wrong_Pilot', 'game_id' => VEX['game_id']], 'Renamed_Vex'],
    'as the victim' => [['name' => 'Wrong_Victim', 'game_id' => MARU['game_id']], 'Renamed_Vex'],
]);

it('does not let the victim talk a kill away', function (array $first, array $second): void {
    reportKills(User::factory()->create(), $first[0], destroyed(['killer' => $first[1], 'reason' => 'Combat']));
    reportKills(User::factory()->create(), $second[0], destroyed(['killer' => $second[1], 'reason' => 'Combat']));

    expect(Kill::query()->sole())
        ->killer->name->toBe('Sample_Vex')
        ->victim->name->toBe('Test-Maru');
})->with([
    'after a witness' => [[ORRIN, VEX], [MARU, MARU]],
    'before the killer' => [[MARU, MARU], [VEX, VEX]],
]);

it('names a victim as soon as anybody tells who that number is', function (): void {
    reportKills(User::factory()->create(), VEX, destroyed());

    expect(Kill::query()->sole()->victim_id)->toBeNull();

    // Maru destroys a ship of Orrin, and Orrin's log names Maru together with the number.
    reportKills(User::factory()->create(), ORRIN, destroyed(['vehicle_id' => '900000000200', 'owner_id' => ORRIN['game_id'], 'killer' => MARU]));

    expect(Kill::query()->where('vehicle_id', '900000000103')->sole()->victim->name)->toBe('Test-Maru')
        ->and(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole()->confirmed_at)->toBeNull()
        ->and(PlayerGameId::query()->where('game_id', ORRIN['game_id'])->sole()->confirmed_at)->not->toBeNull();
});

it('does not mix up the numbers of different servers', function (): void {
    reportKills(User::factory()->create(), VEX, destroyed());
    reportKills(User::factory()->create(), MARU, destroyed(['vehicle_id' => '900000000200', 'owner_id' => VEX['game_id'], 'killer' => MARU], 'PTU'), ['environment' => 'PTU']);

    expect(Kill::query()->where('environment', 'LIVE')->sole()->victim_id)->toBeNull();
});

it('believes the own app of a pilot more than the log of somebody else', function (): void {
    $forged = ['name' => 'Wrong_Pilot', 'game_id' => MARU['game_id']];
    reportKills(User::factory()->create(), VEX, destroyed());
    reportKills(User::factory()->create(), ORRIN, destroyed(['vehicle_id' => '900000000200', 'owner_id' => ORRIN['game_id'], 'killer' => $forged]));

    expect(Kill::query()->where('vehicle_id', '900000000103')->sole()->victim->name)->toBe('Wrong_Pilot');

    reportKills(User::factory()->create(), MARU, destroyed(['vehicle_id' => '900000000300', 'owner_id' => ORRIN['game_id'], 'killer' => MARU]));

    expect(Kill::query()->where('vehicle_id', '900000000103')->sole()->victim->name)->toBe('Test-Maru')
        ->and(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole())->confirmed_at->not->toBeNull()->player->name->toBe('Test-Maru');

    reportKills(User::factory()->create(), ['name' => 'Quiet_Watcher', 'game_id' => '100000000005'], destroyed(['vehicle_id' => '900000000400', 'killer' => $forged, 'owner_id' => ORRIN['game_id']]));

    expect(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole()->player->name)->toBe('Test-Maru');
});

it('does not let an account act as the number of another account', function (): void {
    reportKills(User::factory()->create(), MARU, destroyed(['killer' => VEX]));

    // This app says it is Maru's number under another name, and reports a crash and a kill as that number.
    $thief = User::factory()->create();
    $stolen = ['name' => 'Wrong_Pilot', 'game_id' => MARU['game_id']];

    reportKills($thief, $stolen, destroyed(['vehicle_id' => '900000000200', 'killer' => MARU]))->assertConflict();
    reportKills($thief, $stolen, destroyed(['killer' => $stolen, 'owner_id' => VEX['game_id'], 'vehicle_id' => '900000000300']))->assertConflict();

    expect(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole()->player->name)->toBe('Test-Maru')
        ->and(KillReport::query()->where('user_id', $thief->id)->count())->toBe(0);

    // Once the pilot is verified and the holder is not, the number changes hands.
    app(Pilots::class)->award($thief, 'Wrong_Pilot');
    reportKills($thief, $stolen, destroyed(['vehicle_id' => '900000000400', 'killer' => $stolen, 'owner_id' => VEX['game_id']]));

    expect(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole()->player->name)->toBe('Wrong_Pilot');
});

it('tells a pilot at once that a stranger has their game number, and what to do about it', function (): void {
    // The number is in everybody's log, and this stranger was first to say that it is theirs.
    reportKills(User::factory()->create(), ['name' => 'Wrong_Pilot', 'game_id' => VEX['game_id']], destroyed(['owner_id' => '0']))->assertOk();

    $vex = User::factory()->create();
    reportKills($vex, VEX, destroyed())->assertConflict()->assertExactJson([
        'error' => 'name_taken',
        'message' => 'Another account already reports kills with the game number of Sample_Vex. Show that this pilot is yours to go on.',
        'verify_url' => route('verify', ['pilot' => 'Sample_Vex']),
    ]);
    // Stored as what a bystander saw, it could never be confirmed. So it is not stored, and the app keeps it.
    expect(KillReport::query()->count())->toBe(0);

    app(Pilots::class)->award($vex, 'Sample_Vex');
    reportKills($vex, VEX, destroyed())->assertJsonPath('results.0.status', 'recorded');
    reportKills(User::factory()->create(), MARU, destroyed())->assertOk();

    expect(standings())->toBe([KillStanding::Counted]);
});

it('tells the owner of the site when two verified pilots have the same game number', function (): void {
    [$vex, $orrin] = User::factory(2)->create()->all();
    app(Pilots::class)->award($vex, 'Sample_Vex');
    app(Pilots::class)->award($orrin, 'Example_Orrin');
    reportKills($vex, VEX, destroyed())->assertOk();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'Sample_Vex') && str_contains($message, 'Example_Orrin'));

    reportKills($orrin, ['name' => 'Example_Orrin', 'game_id' => VEX['game_id']], destroyed(['vehicle_id' => '900000000200']))->assertOk();
});

it('follows a pilot who changed the name, with the kills and the losses', function (): void {
    config(['killboard.counting.most_in_a_day' => 1]);
    [$vex, $maru, $orrin] = User::factory(3)->create()->all();
    $renamed = ['name' => 'Vex_Renamed', 'game_id' => VEX['game_id']];
    $scores = fn (string $name): array => array_map(
        fn (array $score): array => array_values($score), app(Board::class)->pilotFacts(Player::findByName($name))['tally'],
    );

    confirmedKill($vex, $maru, '900000000201', '2026-12-03T06:00:00.000Z');
    reportKills($maru, MARU, destroyed(['vehicle_id' => '900000000202', 'owner_id' => VEX['game_id'], 'killer' => MARU]));
    // What only a bystander tells of Vex stays with the name the bystander told, or a stranger could take it along.
    reportKills($orrin, ORRIN, destroyed(['vehicle_id' => '900000000203', 'destroyed_at' => '2026-12-03T07:00:00.000Z']));

    expect($scores('Sample_Vex'))->toBe(['kills' => [2, 1], 'losses' => [1, 0]])
        ->and(Kill::query()->where('vehicle_id', '900000000203')->sole()->isSuspicious())->toBeTrue();

    reportKills($vex, $renamed, destroyed(['vehicle_id' => '900000000204', 'owner_id' => '0']))->assertOk();

    expect(PlayerGameId::query()->where('game_id', VEX['game_id'])->sole()->player->name)->toBe('Vex_Renamed')
        ->and($vex->players()->pluck('name')->sort()->values()->all())->toBe(['Sample_Vex', 'Vex_Renamed'])
        ->and($scores('Vex_Renamed'))->toBe(['kills' => [1, 1], 'losses' => [1, 0]])
        ->and($scores('Sample_Vex'))->toBe(['kills' => [1, 0], 'losses' => [0, 0]])
        // It was one too many beside the kill that has gone to the new name.
        ->and(Kill::query()->where('vehicle_id', '900000000203')->sole()->isSuspicious())->toBeFalse();

    // Both sides still tell the same story, so another report leaves the kill confirmed.
    reportKills($orrin, ORRIN, destroyed(['vehicle_id' => '900000000201', 'destroyed_at' => '2026-12-03T06:00:00.000Z', 'killer' => $renamed]));

    expect(Kill::query()->where('vehicle_id', '900000000201')->sole())->standing->toBe(KillStanding::Counted)->killer->name->toBe('Vex_Renamed');
});

it('leaves the kills and losses of a removed pilot without a name when the pilot comes back with a new one', function (): void {
    [$vex, $maru] = User::factory(2)->create()->all();
    reportKills($maru, MARU, destroyed(['vehicle_id' => '900000000204', 'owner_id' => VEX['game_id'], 'killer' => MARU]))->assertOk();
    reportKills($vex, VEX, destroyed(['vehicle_id' => '900000000201']))->assertOk();
    app(Moderation::class)->anonymize(Player::findByName('Sample_Vex'));
    // The app is still running, and what it says goes on being about a pilot without a name.
    reportKills($vex, VEX, destroyed(['vehicle_id' => '900000000202']))->assertOk();
    reportKills($vex, ['name' => 'Vex_Renamed', 'game_id' => VEX['game_id']], destroyed(['vehicle_id' => '900000000203', 'owner_id' => '0']))->assertOk();

    expect(Kill::query()->with('killer')->whereIn('vehicle_id', ['900000000201', '900000000202'])->get()->pluck('killer.name')->unique()->all())
        ->toBe([Player::query()->whereNotNull('removed_key')->sole()->name])
        ->and(Kill::query()->with('victim')->where('vehicle_id', '900000000204')->sole()->victim->removed_key)->not->toBeNull();
});

it('treats names the same in upper and lower case', function (): void {
    $vex = Player::factory()->create(['name' => 'sample_VEX']);

    reportKills(User::factory()->create(), VEX, destroyed())->assertOk();

    expect(Player::query()->sole()->is($vex))->toBeTrue()
        ->and(Kill::query()->sole()->killer_id)->toBe($vex->id);
});

it('keeps a pilot for the account that came first', function (): void {
    $first = User::factory()->create();
    reportKills($first, VEX, destroyed())->assertOk();

    reportKills(User::factory()->create(), VEX, destroyed(['vehicle_id' => '900000000200']))
        ->assertConflict()
        ->assertExactJson([
            'error' => 'name_taken',
            'message' => 'Another account already reports kills as Sample_Vex. Show that this pilot is yours to go on.',
            'verify_url' => route('verify', ['pilot' => 'Sample_Vex']),
        ]);

    expect(Kill::query()->count())->toBe(1)->and(Player::findByName('Sample_Vex')->user_id)->toBe($first->id);
});

it('works for the account that verified the pilot, and no longer for the other one', function (): void {
    $first = User::factory()->create();
    $owner = User::factory()->create();
    reportKills($first, VEX, destroyed())->assertOk();

    app(Pilots::class)->award($owner, 'Sample_Vex');

    reportKills($owner, VEX, destroyed(['vehicle_id' => '900000000200']))->assertOk()->assertJsonPath('results.0.status', 'recorded');
    reportKills($first, VEX, destroyed(['vehicle_id' => '900000000300']))->assertConflict();
});

it('lets one account report with several pilots', function (): void {
    $user = User::factory()->create();
    reportKills($user, VEX, destroyed())->assertOk();
    reportKills($user, ORRIN, destroyed(['vehicle_id' => '900000000200', 'killer' => ORRIN]))->assertOk();

    expect($user->players()->count())->toBe(2)->and(Kill::query()->count())->toBe(2);
});

it('answers every kill of a report by itself', function (): void {
    $user = User::factory()->create();
    reportKills($user, VEX, destroyed());

    $statuses = reportKills($user, VEX, [
        destroyed(['vehicle_id' => '900000000200', 'owner_id' => '0']),
        destroyed(),
        destroyed(['vehicle_id' => '900000000300']),
        // The same explosion twice with slightly different times.
        destroyed(['vehicle_id' => '900000000300', 'destroyed_at' => '2026-12-03T09:00:01.000Z']),
    ])->assertOk()->json('results.*.status');

    expect($statuses)->toBe(['ignored', 'duplicate', 'recorded', 'duplicate']);
});

it('refuses an outdated app before it reads the rest', function (): void {
    config()->set('killboard.app', [...config('killboard.app'), 'minimum_version' => '1.2.0', 'version' => '1.3.0', 'download_url' => 'https://example.com/app.exe']);
    $user = User::factory()->create();

    reportKills($user, VEX, [], ['app_version' => '1.1.9', 'pilot' => null])
        ->assertStatus(426)
        ->assertJson(['error' => 'update_required', 'latest' => ['version' => '1.3.0', 'url' => 'https://example.com/app.exe']])
        ->assertJsonPath('message', fn (string $message): bool => $message !== '');

    expect(Player::query()->count())->toBe(0);

    reportKills($user, VEX, destroyed(), ['app_version' => '1.2.0+0123abcd'])->assertOk();
});

it('refuses a report it cannot read', function (array $kill, array $body, string $field): void {
    reportKills(User::factory()->create(), VEX, destroyed($kill), $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(Kill::query()->count())->toBe(0)->and(Player::query()->count())->toBe(0);
})->with([
    'no version' => [[], ['app_version' => null], 'app_version'],
    'unknown server' => [[], ['environment' => 'MOON'], 'environment'],
    'pilot with a space' => [[], ['pilot' => ['name' => 'Sample Vex', 'game_id' => '1']], 'pilot.name'],
    'pilot without a number' => [[], ['pilot' => ['name' => 'Sample_Vex', 'game_id' => '0']], 'pilot.game_id'],
    'number instead of text' => [[], ['pilot' => ['name' => 'Sample_Vex', 'game_id' => 100000000001]], 'pilot.game_id'],
    'no kills' => [[], ['kills' => []], 'kills'],
    'kills that are no list' => [[], ['kills' => ['a' => []]], 'kills'],
    'bad vehicle' => [['vehicle_class' => 'RSI Mantis<script>'], [], 'kills.0.vehicle_class'],
    'bad vehicle number' => [['vehicle_id' => '12x'], [], 'kills.0.vehicle_id'],
    'bad owner' => [['owner_id' => '-5'], [], 'kills.0.owner_id'],
    'bad killer' => [['killer' => ['name' => "Robert'); --", 'game_id' => '1']], [], 'kills.0.killer.name'],
    'no killer' => [['killer' => null], [], 'kills.0.killer'],
    'bad reason' => [['reason' => 'Self Destruct'], [], 'kills.0.reason'],
    'neither yes nor no about the controls' => [['at_controls' => 'maybe'], [], 'kills.0.at_controls'],
    'time without milliseconds' => [['destroyed_at' => '2026-12-03T09:00:00Z'], [], 'kills.0.destroyed_at'],
    'time in another zone' => [['destroyed_at' => '2026-12-03T09:00:00.065+02:00'], [], 'kills.0.destroyed_at'],
    'a date that does not exist' => [['destroyed_at' => '2026-02-31T09:08:07.065Z'], [], 'kills.0.destroyed_at'],
    'bad place source' => [['place' => ['source' => 'guess']], [], 'kills.0.place.source'],
    'endless place' => [['place' => ['source' => 'telemetry', 'hierarchy' => array_fill(0, 9, ['id' => '1', 'name' => 'x'])]], [], 'kills.0.place.hierarchy'],
    'control characters' => [['place' => ['source' => 'log', 'station_name' => "Test\u{0000}Station"]], [], 'kills.0.place.station_name'],
]);

it('refuses a malformed key and too many kills at once', function (): void {
    $user = User::factory()->create();

    reportKills($user, VEX, [['key' => 'abc'] + destroyed()])->assertJsonValidationErrors('kills.0.key');
    reportKills($user, VEX, [destroyed(), destroyed()])->assertJsonValidationErrors('kills.1.key');
    reportKills($user, VEX, array_map(fn (int $number): array => destroyed(['vehicle_id' => (string) (900000000000 + $number)]), range(1, 51)))
        ->assertJsonValidationErrors('kills');

    expect(Kill::query()->count())->toBe(0);
});

it('stores only the fields it knows', function (): void {
    reportKills(User::factory()->create(), VEX, destroyed() + ['raw_line' => 'a line of the log']);

    expect(KillReport::query()->sole()->payload)->not->toHaveKey('raw_line');
});

it('records kills on test servers', function (): void {
    reportKills(User::factory()->create(), VEX, destroyed(environment: 'PTU'), ['environment' => 'PTU'])->assertJsonPath('results.0.status', 'recorded');

    expect(Kill::query()->sole()->environment)->toBe('PTU');
});

it('finds the ship whatever the case of its class name', function (): void {
    $ship = Ship::factory()->create(['class_name' => 'RSI_Mantis']);

    reportKills(User::factory()->create(), VEX, destroyed(['vehicle_class' => 'rsi_mantis']));

    expect(Kill::query()->sole()->ship_id)->toBe($ship->id);
});

it('shows a new kill at once', function (): void {
    expect(app(Board::class)->latest())->toBeNull();

    reportKills(User::factory()->create(), VEX, destroyed());
    $kill = Kill::query()->sole();

    expect(app(Board::class)->latest())->id->toBe($kill->id)->victim->toBeNull();

    reportKills(User::factory()->create(), MARU, destroyed());

    expect(app(Board::class)->latest())->reports->toBe(2)->victim->name->toBe('Test-Maru');
});

it('looks up profiles in the background, and only when that is due', function (): void {
    Http::fake();
    Player::factory()->create(['name' => 'Test-Maru', 'profile_checked_at' => now()->subDays(29)]);
    Player::factory()->create(['name' => 'Example_Orrin', 'profile_checked_at' => now()->subDays(31)]);

    reportKills(User::factory()->create(), ORRIN, destroyed());

    Queue::assertPushed(RefreshPlayerProfile::class, 2);
    Queue::assertPushed(RefreshPlayerProfile::class, fn (RefreshPlayerProfile $job): bool => $job->player->name === 'Sample_Vex');
    Queue::assertPushed(RefreshPlayerProfile::class, fn (RefreshPlayerProfile $job): bool => $job->player->name === 'Example_Orrin');
    Http::assertNothingSent();
});

it('asks the app to try again while another request has the lock', function (): void {
    Sleep::fake(syncWithCarbon: true);
    Cache::lock('kill:LIVE:900000000103', 60)->get();

    reportKills(User::factory()->create(), VEX, destroyed())->assertServiceUnavailable()->assertHeader('Retry-After');

    expect(Kill::query()->count())->toBe(0);
});

it('rather asks the app to try again than works without a lock', function (): void {
    Cache::extend('broken', fn () => Cache::repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): never
        {
            throw new RuntimeException('made-up outage');
        }
    }));
    config()->set('cache.stores.broken', ['driver' => 'broken']);
    config()->set('cache.default', 'broken');

    reportKills(User::factory()->create(), VEX, destroyed())->assertServiceUnavailable()->assertHeader('Retry-After');

    expect(Kill::query()->count())->toBe(0);
});

it('limits each account to 120 requests a minute, with any number of PCs', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('Test-PC', ['report-kills'])->plainTextToken;

    foreach (range(1, 120) as $ignored) {
        $this->withToken($token)->getJson('/api/app/v1/session')->assertOk();
    }

    $this->withToken($token)->getJson('/api/app/v1/session')->assertTooManyRequests()->assertHeader('Retry-After');

    app('auth')->forgetGuards();
    $this->withToken($user->createToken('Other-PC', ['report-kills'])->plainTextToken)->getJson('/api/app/v1/session')->assertTooManyRequests();

    app('auth')->forgetGuards();
    $this->withToken(User::factory()->create()->createToken('Test-PC', ['report-kills'])->plainTextToken)->getJson('/api/app/v1/session')->assertOk();
});

it('asks an app that sends too much to send the rest later, and says nothing else', function (): void {
    config()->set('killboard.ingest.max_per_day', 2);
    $user = User::factory()->create();

    reportKills($user, VEX, [destroyed(), destroyed(['vehicle_id' => '900000000200'])])->assertOk();
    reportKills($user, VEX, destroyed(['vehicle_id' => '900000000300']))->assertTooManyRequests()
        ->assertHeader('Retry-After', 3600)->assertJsonPath('message', 'The app sends the rest later.');
    reportKills(User::factory()->create(), MARU, destroyed(['vehicle_id' => '900000000300', 'killer' => MARU, 'owner_id' => VEX['game_id']]))->assertOk();

    // Deleting the account does not start the day afresh.
    $this->actingAs($user, 'web')->delete('/account')->assertRedirect();
    $again = User::factory()->create(['discord_id' => $user->discord_id]);
    reportKills($again, VEX, destroyed(['vehicle_id' => '900000000400']))->assertTooManyRequests();

    $this->travel(25)->hours();
    reportKills($again, VEX, destroyed(['vehicle_id' => '900000000400']))->assertOk();

    expect(Kill::query()->count())->toBe(4);
});

it('keeps no pilot of a name it refuses', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 8) as $number) {
        reportKills($user, ['name' => "Junk_{$number}", 'game_id' => (string) $number], destroyed(['owner_id' => '0']))->assertStatus($number <= 5 ? 200 : 409);
    }

    expect(Player::query()->count())->toBe(5);
});

it('turns a flood away before it reads it', function (Closure $kills): void {
    reportKills(User::factory()->create(), VEX, $kills())->assertUnprocessable()->assertJsonValidationErrors('kills');
})->with([
    'too many' => [fn (): array => array_fill(0, 20000, ['a' => ['b' => 1]])],
    'too much in one' => [fn (): array => [destroyed(['place' => [...near('x'), 'hierarchy' => array_fill(0, 4000, ['id' => 'x'])]])]],
]);

it('looks up a limited number of profiles for one account in a day', function (): void {
    config()->set('killboard.rsi.lookups_per_day', 2);

    reportKills(User::factory()->create(), ORRIN, array_map(fn (int $number): array => destroyed([
        'vehicle_id' => "90000000010{$number}",
        'killer' => ['name' => "Made_Up_{$number}", 'game_id' => "10000000010{$number}"],
    ]), range(1, 5)))->assertOk();

    Queue::assertPushedTimes(RefreshPlayerProfile::class, 2);
    Queue::assertPushedOn('profiles', RefreshPlayerProfile::class);
});

it('lets an account claim a few pilots without showing that they are its own', function (): void {
    $user = User::factory()->create();
    Player::factory()->count(5)->for($user)->create();

    reportKills($user, VEX, destroyed())
        ->assertConflict()
        ->assertJsonPath('error', 'name_taken')
        ->assertJsonPath('message', 'This account already reports kills as several pilots. Show that Sample_Vex is yours to go on.');

    $user->players()->first()->update(['verified_at' => now()]);

    reportKills($user, VEX, destroyed())->assertOk();
});

it('gives a pilot one number on each server', function (): void {
    $user = User::factory()->create();
    reportKills($user, VEX, destroyed());
    reportKills($user, VEX, destroyed(['vehicle_id' => '900000000200'], 'PTU'), ['environment' => 'PTU']);
    reportKills($user, ['name' => 'Sample_Vex', 'game_id' => MARU['game_id']], destroyed(['vehicle_id' => '900000000300', 'owner_id' => ORRIN['game_id']]));

    expect(PlayerGameId::query()->whereNotNull('confirmed_at')->orderBy('environment')->get(['environment', 'game_id'])->toArray())->toBe([
        ['environment' => 'LIVE', 'game_id' => MARU['game_id']],
        ['environment' => 'PTU', 'game_id' => VEX['game_id']],
    ]);
});

it('moves the kills of a PC whose clock is wrong', function (): void {
    // It is 09:09:06, but this PC thinks it is 11:09:06.
    reportKills(User::factory()->create(), VEX, destroyed(['destroyed_at' => '2026-12-03T11:00:00.065Z']), ['sent_at' => '2026-12-03T11:09:06.000Z'])
        ->assertJsonPath('results.0.status', 'recorded');
    reportKills(User::factory()->create(), MARU, destroyed(), ['sent_at' => '2026-12-03T09:09:05.000Z'])
        ->assertJsonPath('results.0.status', 'confirmed');

    expect(Kill::query()->sole()->destroyed_at->format('Y-m-d H:i:s.v'))->toBe('2026-12-03 09:00:00.065');
});

it('records the kills of a pilot whose name looks like an NPC', function (): void {
    $ace = ['name' => 'Turret_Ace', 'game_id' => VEX['game_id']];

    reportKills(User::factory()->create(), ORRIN, destroyed(['killer' => $ace]))->assertJsonPath('results.0.status', 'ignored');
    reportKills(User::factory()->create(), $ace, destroyed(['killer' => $ace]))->assertJsonPath('results.0.status', 'recorded');
});

it('keeps no names and numbers in the report itself', function (): void {
    reportKills(User::factory()->create(), VEX, destroyed(['place' => near('Stanton_2b_Daymar')]));

    expect(json_encode(KillReport::query()->sole()->payload))
        ->not->toContain('Sample_Vex')->not->toContain(VEX['game_id'])->not->toContain(MARU['game_id']);
});
