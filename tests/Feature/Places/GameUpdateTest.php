<?php

use App\Models\Kill;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
| The next game update from beginning to end: pilots report kills from the star system Castra before the list of places
| has it, the list learns it, and later the game gives some of its places other names. Everything in it is made up.
*/

/**
 * Reports a kill the way the app does, each from an account of its own.
 *
 * @param  array<string, mixed>  $place
 */
function killDuringUpdate(array $place): Kill
{
    $number = Kill::query()->count() + 1;
    $pilot = ['name' => "Sample_Pilot{$number}", 'game_id' => (string) (100000000000 + $number)];
    $token = User::factory()->create()->createToken('Test-PC', ['report-kills'])->plainTextToken;
    app('auth')->forgetGuards();

    test()->withToken($token)->postJson('/api/app/v1/kills', [
        'app_version' => '1.0.0', 'environment' => 'LIVE', 'game_version' => '5.1.0', 'pilot' => $pilot,
        'kills' => [[
            'key' => hash('sha256', (string) $number),
            'destroyed_at' => now()->subMinute()->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => (string) (900000000000 + $number),
            'vehicle_class' => 'RSI_Mantis',
            'owner_id' => '100000009999',
            'killer' => $pilot,
            'reason' => 'Combat',
            'place' => $place,
        ]],
    ])->assertOk()->assertJsonPath('results.0.status', 'recorded');

    return Kill::query()->latest('id')->firstOrFail();
}

/**
 * @return array<string, array<string, mixed>>
 */
function reportsFromCastra(): array
{
    $near = fn (string $body): array => ['source' => 'log', 'body' => $body, 'station' => null, 'station_name' => null, 'at_station' => false];
    $at = fn (string $station, ?string $body = null, ?string $name = null): array => ['source' => 'log', 'body' => $body, 'station' => $station, 'station_name' => $name, 'at_station' => true];
    $telemetry = fn (array ...$levels): array => ['source' => 'telemetry', 'hierarchy' => array_map(fn (array $level): array => ['id' => $level[0], 'name' => $level[1]], $levels)];

    return [
        'planet' => $near('OOC_Castra_1_Anvil'),
        'moon' => $near('castra1a'),
        'between planets' => $near('castra2_l4'),
        'city' => $at('Castra1_PortHalden'),
        'rest stop' => $at('RR_CAS_L1', 'castra1_l1'),
        'gateway there' => $at('RR_JP_CastraPyro', null, 'Pyro Gateway'),
        'gateway here' => $at('RR_JP_PyroCastra', null, 'Castra Gateway'),
        'telemetry' => $telemetry(['Castra', 'Castra System'], ['Castra1', 'Halden'], ['Castra1a', 'Little Ember']),
        'telemetry in another language' => $telemetry(['Castra', 'Кастра'], ['Castra1a', 'Уголёк']),
        'telemetry, only the system' => $telemetry(['Castra', 'Кастра']),
        'telemetry without codes' => $telemetry(['', 'Castra System'], ['', 'Port Halden']),
        'old moon' => $near('OOC_Stanton_2b_Daymar'),
    ];
}

/**
 * Runs the nightly update with the list as the API has it on that day.
 *
 * @param  list<array{0: string, 1: string, 2?: string, 3?: string}>  $places  name, type, code and star system
 */
function nightAfterUpdate(array $places): void
{
    test()->travel(1)->days();
    Http::swap(new Factory);
    Http::fake(['*/api/locations*' => Http::response(['data' => array_map(fn (array $place): array => [
        'name' => $place[0], 'type' => ['name' => $place[1]], 'tag' => ['name' => $place[2] ?? null], 'system' => $place[3] ?? 'Castra System',
        'parent' => ['name' => 'Castra'], 'child_count' => 1, 'hide_in_starmap' => false,
    ], $places), 'meta' => ['last_page' => 1]]), '*' => Http::response()]);

    test()->artisan('places:sync')->assertSuccessful();
}

/**
 * @param  array<string, Kill>  $kills
 * @return array<string, array{0: string|null, 1: string|null}>
 */
function placesOf(array $kills): array
{
    return array_map(fn (Kill $kill): array => [$kill->fresh()->system, $kill->fresh()->place], $kills);
}

it('follows a game update: before the list knows the new places, after it, and after they are renamed', function () {
    Sleep::fake();
    Http::fake();

    $old = array_map(killDuringUpdate(...), reportsFromCastra());

    $before = [
        'planet' => ['Castra', 'Anvil'],
        'moon' => ['Castra', 'Castra 1A'],
        'between planets' => ['Castra', 'Castra 2 L4'],
        'city' => ['Castra', 'Port Halden'],
        'rest stop' => ['Castra', 'RR CAS L1'],
        'gateway there' => ['Castra', 'Pyro Gateway'],
        'gateway here' => ['Pyro', 'Castra Gateway'],
        'telemetry' => ['Castra', 'Little Ember'],
        'telemetry in another language' => ['Castra', 'Уголёк'],
        'telemetry, only the system' => ['Castra', null],
        'telemetry without codes' => ['Castra', 'Port Halden'],
        'old moon' => ['Stanton', 'Daymar'],
    ];
    expect(placesOf($old))->toBe($before);

    $list = [
        ['Castra System', 'SolarSystem'],
        ['Castra', 'Star', 'Castra'],
        ['Halden', 'Planet', 'Castra1'],
        ['Veil', 'Planet', 'Castra2'],
        ['Little Ember', 'Moon', 'Castra1a'],
        ['Port Halden', 'LandingZone', 'PortHalden'],
        ['CAS-L1 Quiet Lantern Station', 'Manmade'],
        ['Pyro Gateway', 'Manmade'],
        ['Castra Gateway', 'Manmade', null, 'Pyro System'],
        ['Daymar', 'Moon', 'Stanton2b', 'Stanton System'],
    ];
    nightAfterUpdate($list);

    $after = [
        ...$before,
        'planet' => ['Castra', 'Halden'],
        'moon' => ['Castra', 'Little Ember'],
        'between planets' => ['Castra', 'Veil L4'],
        'rest stop' => ['Castra', 'CAS-L1 Quiet Lantern Station'],
        'telemetry in another language' => ['Castra', 'Little Ember'],
    ];
    expect(placesOf($old))->toBe($after);

    // Whoever reports from there now gets the same names.
    $new = array_map(killDuringUpdate(...), reportsFromCastra());
    expect(placesOf($new))->toBe($after);

    // A kill that was stored with its old name while the others were being renamed.
    $late = killDuringUpdate(reportsFromCastra()['moon']);
    $late->update(['place' => 'Castra 1A']);

    $list[4][0] = 'Great Ember';
    $list[6][0] = 'CAS-L1 Loud Lantern Station';
    nightAfterUpdate($list);

    $renamed = [
        ...$after,
        'moon' => ['Castra', 'Great Ember'],
        'rest stop' => ['Castra', 'CAS-L1 Loud Lantern Station'],
        'telemetry' => ['Castra', 'Great Ember'],
        'telemetry in another language' => ['Castra', 'Great Ember'],
    ];
    expect(placesOf($old))->toBe($renamed)
        ->and(placesOf($new))->toBe($renamed)
        ->and($late->fresh()->place)->toBe('Great Ember');
});

it('gives the kills of a star system nobody had heard of its real name', function () {
    Sleep::fake();
    Http::fake();
    $level = fn (string $id, string $name): array => ['id' => $id, 'name' => $name];
    $report = fn (array ...$levels): array => ['source' => 'telemetry', 'hierarchy' => [$level('Odrin', 'Одрин'), ...$levels]];
    $reports = ['moon' => $report($level('Odrin1a', 'Искра')), 'cave' => $report($level('Odrin1a_Cave_7', 'Пещера')), 'system' => $report()];

    $old = array_map(killDuringUpdate(...), $reports);
    expect(placesOf($old))->toBe(['moon' => ['Одрин', 'Искра'], 'cave' => ['Одрин', 'Пещера'], 'system' => ['Одрин', null]]);

    nightAfterUpdate([['Odrin', 'Star', 'Odrin', 'Odrin System'], ['Spark', 'Moon', 'Odrin1a', 'Odrin System']]);

    $names = ['moon' => ['Odrin', 'Spark'], 'cave' => ['Odrin', 'Пещера'], 'system' => ['Odrin', null]];
    expect(placesOf($old))->toBe($names)
        ->and(placesOf(array_map(killDuringUpdate(...), $reports)))->toBe($names);
});
