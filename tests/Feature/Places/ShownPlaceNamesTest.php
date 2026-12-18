<?php

use App\Jobs\RenameKillPlaces;
use App\Models\Kill;
use App\Models\Place;
use App\Models\PlaceSighting;
use App\Models\User;
use App\Services\Board;
use App\Services\Kills\KillIngestor;
use App\Services\Places\PlaceNames;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| Names the game showed to the people who report kills. They come from computers nobody here controls: a game can
| run with a translation, and a file can be edited.
*/

const NEW_STATION = 'Stanton_New_Thing';

/**
 * @return array<string, mixed>
 */
function stationShownAs(?string $name, string $station = NEW_STATION, ?string $body = null): array
{
    return ['source' => 'log', 'body' => $body, 'station' => $station, 'station_name' => $name, 'at_station' => true];
}

/**
 * @return array{system: string|null, place: string|null, place_code: string|null, place_source: string|null}
 */
function learnedFrom(?string $name, ?User $reporter = null): array
{
    $names = app(PlaceNames::class);
    $names->learn($reporter ?? User::factory()->create(), stationShownAs($name));

    return $names->resolve(stationShownAs($name));
}

/**
 * @param  array<string, mixed>  $place
 */
function reportKillAt(array $place, int $number): Kill
{
    $results = app(KillIngestor::class)->ingest(User::factory()->create(), [
        'app_version' => '1.0.0', 'environment' => 'LIVE', 'game_version' => '4.10.3',
        'pilot' => ['name' => "Sample_Pilot{$number}", 'game_id' => (string) (100000000000 + $number)],
        'kills' => [[
            'key' => hash('sha256', (string) $number),
            'destroyed_at' => now()->subMinutes(5)->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => (string) (900000000000 + $number),
            'vehicle_class' => 'RSI_Mantis',
            'owner_id' => '100000009999',
            'killer' => ['name' => "Sample_Pilot{$number}", 'game_id' => (string) (100000000000 + $number)],
            'reason' => 'Combat',
            'pilot_ship_class' => null,
            'place' => $place,
        ]],
    ]);

    expect($results[0]['status'])->toBe('recorded');

    return Kill::query()->latest('id')->firstOrFail();
}

it('needs two accounts that saw the same name', function () {
    $joker = User::factory()->create();

    expect(learnedFrom('Joke Name', $joker)['place'])->toBe('New Thing')
        ->and(learnedFrom('Joke Name', $joker)['place'])->toBe('New Thing')
        ->and(learnedFrom('Neues Ding')['place'])->toBe('New Thing')
        ->and(learnedFrom("Kel's Rest")['place'])->toBe('New Thing')
        ->and(learnedFrom("KEL'S REST")['place'])->toBeIn(["Kel's Rest", "KEL'S REST"])
        ->and(learnedFrom('新东西')['place'])->toBeIn(["Kel's Rest", "KEL'S REST"])
        ->and(learnedFrom(null)['place'])->toBeIn(["Kel's Rest", "KEL'S REST"]);
});

it('cleans and shortens what it was told', function (string $shown, string $name) {
    learnedFrom($shown);

    expect(learnedFrom($shown)['place'])->toBe($name);
})->with([
    'markup and control characters' => ["Kel's  <b>Rest</b>\x00\n (East)", "Kel's b Rest b (East)"],
    'too long' => [str_repeat('Long ', 40), trim(str_repeat('Long ', 12))],
]);

it('needs one account only when the list knows the name in that star system', function () {
    Place::factory()->create(['system' => 'Stanton', 'name' => "Kel's Rest"]);
    Place::factory()->create(['system' => 'Pyro', 'name' => 'Far Away']);

    expect(learnedFrom('Far Away')['place'])->toBe('New Thing')
        ->and(learnedFrom("KEL'S REST")['place'])->toBe("Kel's Rest")
        ->and(learnedFrom('Joke Name')['place'])->toBe("Kel's Rest");
});

it('does not let one account overrule what two accounts agree on', function () {
    Place::factory()->create(['system' => 'Stanton', 'name' => 'Real Place Elsewhere']);
    learnedFrom("Kel's Rest");
    learnedFrom("Kel's Rest");

    expect(learnedFrom('Real Place Elsewhere')['place'])->toBe("Kel's Rest")
        ->and(learnedFrom('Real Place Elsewhere')['place'])->toBe('Real Place Elsewhere');
});

it('does not let one account name a rest stop, whose code says where it is', function () {
    $names = app(PlaceNames::class);
    $report = fn () => $names->learn(User::factory()->create(), stationShownAs('Checkmate', 'RR_P1_L4'));

    $report();
    expect($names->forCode('RR_P1_L4')['place'])->toBe('Pyro I L4');

    $report();
    expect($names->forCode('RR_P1_L4')['place'])->toBe('Checkmate');
});

it('uses the spelling and the star system most accounts saw', function (string $odd) {
    Place::factory()->create(['system' => 'Nyx', 'name' => 'Twin Gate']);
    Place::factory()->create(['system' => 'Pyro', 'name' => 'Twin Gate']);
    $names = app(PlaceNames::class);

    foreach ([$odd, "Kel's Rest", "Kel's Rest"] as $spelling) {
        learnedFrom($spelling);
    }

    foreach (['Aaa_1', 'nyx1', 'nyx1'] as $body) {
        $names->learn(User::factory()->create(), stationShownAs('Twin Gate', 'TransitPoint_Beta', $body));
    }
    $names->learn(User::factory()->create(), stationShownAs('Twin Gate', 'TransitPoint_Beta', 'Castra1'));

    expect($names->forCode(NEW_STATION)['place'])->toBe("Kel's Rest")
        ->and($names->forCode('TransitPoint_Beta')['system'])->toBe('Nyx');
})->with(["KEL'S REST", "kel's rest"]);

it('never takes a whole star system for the place somebody named', function () {
    Http::fake();
    $telemetry = fn (string $id, string $name): array => ['source' => 'telemetry', 'hierarchy' => [['id' => $id, 'name' => $name]]];
    $kills = [
        reportKillAt(['source' => 'log', 'body' => 'OOC_Stanton'], 1),
        reportKillAt($telemetry('OOC_Stanton', 'Stanton'), 2),
        reportKillAt($telemetry('Zorya', 'Заря'), 3),
    ];

    foreach (['OOC_Stanton' => 'Grim HEX', 'Zorya' => 'Checkmate'] as $code => $name) {
        reportKillAt(stationShownAs($name, $code), strlen($code));
    }

    expect(array_map(fn (Kill $kill): array => array_values($kill->fresh()->only('system', 'place')), $kills))
        ->toBe([['Stanton', null], ['Stanton', null], ['Заря', null]])
        ->and(reportKillAt($telemetry('Zorya', 'Заря'), 4)->only('system', 'place'))->toBe(['system' => 'Заря', 'place' => null]);
});

it('does not take the numbers of telemetry levels for places', function () {
    Http::fake();
    $telemetry = fn (string $name): array => ['source' => 'telemetry', 'hierarchy' => [['id' => '1', 'name' => 'Stanton'], ['id' => '2', 'name' => $name]]];

    expect(reportKillAt($telemetry('Daymar'), 1)->place)->toBe('Daymar')
        ->and(reportKillAt($telemetry('Daymar'), 2)->place)->toBe('Daymar')
        ->and(reportKillAt($telemetry('Yela'), 3)->only('place', 'place_code'))->toBe(['place' => 'Yela', 'place_code' => null]);
});

it('finds the star system of a station in the rest of the report when its code does not tell', function () {
    Place::factory()->create(['system' => 'Pyro', 'name' => 'Twin Gate']);
    Place::factory()->create(['system' => 'Nyx', 'name' => 'Twin Gate']);
    $names = app(PlaceNames::class);

    $names->learn(User::factory()->create(), stationShownAs('Twin Gate', 'TransitPoint_Alpha'));
    expect($names->forCode('TransitPoint_Alpha')['place'])->toBe('Transit Point Alpha');

    $names->learn(User::factory()->create(), stationShownAs('Twin Gate', 'TransitPoint_Beta', 'nyx1'));
    expect($names->forCode('TransitPoint_Beta'))->toBe(['system' => 'Nyx', 'place' => 'Twin Gate', 'is_settled' => true]);
});

it('does not even remember names for places it knows', function () {
    $names = app(PlaceNames::class);

    foreach (['RR_P2_L4', 'Stanton3_Area18', 'OOC_Stanton_2b_Daymar', 'RR_JP_NyxCastra'] as $code) {
        $names->learn(User::factory()->create(), stationShownAs('Joke Name', $code));
        $names->learn(User::factory()->create(), stationShownAs('Joke Name', $code));
    }
    $names->learn(User::factory()->create(), null);
    $names->learn(User::factory()->create(), ['source' => 'telemetry', 'hierarchy' => 'Stanton', 'station' => ['x'], 'station_name' => 5]);

    expect(PlaceSighting::query()->count())->toBe(0)->and($names->forCode('RR_P2_L4')['place'])->toBe('Checkmate');
});

it('lets the pattern of a code win over a name two accounts agree on', function () {
    $names = app(PlaceNames::class);
    $names->learn(User::factory()->create(), stationShownAs('Joke Name', 'RR_P1_L4'));
    $names->learn(User::factory()->create(), stationShownAs('Joke Name', 'RR_P1_L4'));

    expect($names->forCode('RR_P1_L4')['place'])->toBe('Pyro I L4');
});

it('gives all kills at one code the same name, also those reported before', function () {
    Http::fake();
    $first = reportKillAt(stationShownAs('Neues Ding'), 1);
    expect($first->only('system', 'place'))->toBe(['system' => 'Stanton', 'place' => 'New Thing']);

    $second = reportKillAt(stationShownAs("Kel's Rest"), 2);
    expect($second->place)->toBe('New Thing');

    $before = $first->updated_at->toDateTimeString();
    $this->travel(1)->minutes();
    $third = reportKillAt(stationShownAs("Kel's Rest"), 3);

    expect($third->place)->toBe("Kel's Rest")
        ->and($first->fresh()->place)->toBe("Kel's Rest")
        ->and($second->fresh()->place)->toBe("Kel's Rest")
        ->and($first->fresh()->updated_at->toDateTimeString())->toBe($before);
});

it('renames in the background, and only when the name changed', function () {
    Queue::fake();

    learnedFrom("Kel's Rest");
    Queue::assertNothingPushed();

    learnedFrom("Kel's Rest");
    Queue::assertPushed(RenameKillPlaces::class, fn (RenameKillPlaces $job): bool => $job->code === NEW_STATION);

    learnedFrom("Kel's Rest");
    Queue::assertPushedTimes(RenameKillPlaces::class, 1);
});

it('leaves kills at other codes alone and refreshes the pages once', function () {
    $here = Kill::factory()->count(2)->create(['place' => 'New Thing', 'place_code' => NEW_STATION]);
    $there = Kill::factory()->create(['place' => 'Old spelling', 'place_code' => 'Stanton_Other_Thing']);
    $this->spy(Board::class)->shouldReceive('refresh')->once();

    learnedFrom("Kel's Rest");
    learnedFrom("Kel's Rest");

    expect($here->map->fresh()->pluck('place')->unique()->all())->toBe(["Kel's Rest"])
        ->and($there->fresh()->place)->toBe('Old spelling');
});

it('keeps the name the telemetry gave until its code has one for everybody', function () {
    Http::fake();
    $telemetry = fn (string $name): array => ['source' => 'telemetry', 'hierarchy' => [['id' => 'Stanton', 'name' => 'Stanton'], ['id' => NEW_STATION, 'name' => $name]]];

    $first = reportKillAt($telemetry('Neues Ding'), 1);
    expect($first->only('system', 'place', 'place_code', 'place_source'))
        ->toBe(['system' => 'Stanton', 'place' => 'Neues Ding', 'place_code' => NEW_STATION, 'place_source' => 'telemetry']);

    expect(reportKillAt($telemetry("Kel's Rest"), 2)->place)->toBe("Kel's Rest")
        ->and($first->fresh()->place)->toBe('Neues Ding');

    reportKillAt($telemetry("Kel's Rest"), 3);
    expect($first->fresh()->only('system', 'place', 'place_source'))->toBe(['system' => 'Stanton', 'place' => "Kel's Rest", 'place_source' => 'telemetry'])
        ->and(reportKillAt(stationShownAs(null), 4)->place)->toBe("Kel's Rest");
});
