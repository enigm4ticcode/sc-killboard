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
use App\Services\Kills\Pilots;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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

it('counts only so many ships of the same victim for one pilot within a day', function (): void {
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

it('does not count more ships than one pilot plausibly destroys', function (string $limit, array $times): void {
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

it('leaves kills that are not confirmed out of the reckoning', function (): void {
    config(['killboard.counting.most_of_one_victim_in_a_day' => 1]);
    [$vex, $maru] = User::factory(2)->create()->all();

    reportKills($vex, VEX, destroyed(['vehicle_id' => '900000000201', 'destroyed_at' => '2026-12-03T06:00:00.000Z']));
    confirmedKill($vex, $maru, '900000000202', '2026-12-03T07:00:00.000Z');

    expect(standings())->toBe([KillStanding::Unconfirmed, KillStanding::Counted]);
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

    reportKills($thief, $stolen, destroyed(['vehicle_id' => '900000000200', 'killer' => MARU]))->assertJsonPath('results.0.status', 'ignored');
    reportKills($thief, $stolen, destroyed(['killer' => $stolen, 'owner_id' => VEX['game_id'], 'vehicle_id' => '900000000300']));

    expect(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole()->player->name)->toBe('Test-Maru')
        ->and(KillReport::query()->where('user_id', $thief->id)->sole()->role)->toBe(ReporterRole::Witness);

    // Once the pilot is verified and the holder is not, the number changes hands.
    app(Pilots::class)->award($thief, 'Wrong_Pilot');
    reportKills($thief, $stolen, destroyed(['vehicle_id' => '900000000400', 'killer' => $stolen, 'owner_id' => VEX['game_id']]));

    expect(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole()->player->name)->toBe('Wrong_Pilot');
});

it('follows a pilot who changed the name', function (): void {
    $user = User::factory()->create();
    reportKills($user, MARU, destroyed());
    reportKills($user, ['name' => 'Test-Maru-Two', 'game_id' => MARU['game_id']], destroyed(['vehicle_id' => '900000000200']));

    expect(PlayerGameId::query()->where('game_id', MARU['game_id'])->sole()->player->name)->toBe('Test-Maru-Two')
        ->and($user->players()->pluck('name')->sort()->values()->all())->toBe(['Test-Maru', 'Test-Maru-Two']);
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
    expect(app(Board::class)->latestId())->toBe(0);

    reportKills(User::factory()->create(), VEX, destroyed());
    $kill = Kill::query()->sole();

    expect(app(Board::class)->latestId())->toBe($kill->id)
        ->and(app(Board::class)->latest()['victim'])->toBeNull();

    reportKills(User::factory()->create(), MARU, destroyed());

    expect(app(Board::class)->latest())->reports->toBe(2)->victim->name->toBe('Test-Maru');
});

it('looks up profiles in the background, and only when that is due', function (): void {
    Http::fake();
    Player::factory()->create(['name' => 'Test-Maru', 'profile_checked_at' => now()->subDays(6)]);
    Player::factory()->create(['name' => 'Example_Orrin', 'profile_checked_at' => now()->subDays(8)]);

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

it('takes a limited number of kills from one account in a day', function (): void {
    config()->set('killboard.ingest.max_per_day', 2);
    $user = User::factory()->create();

    reportKills($user, VEX, [destroyed(), destroyed(['vehicle_id' => '900000000200'])])->assertOk();
    reportKills($user, VEX, destroyed(['vehicle_id' => '900000000300']))->assertTooManyRequests()->assertHeader('Retry-After', 3600);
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
