<?php

use App\Jobs\RenameKillPlaces;
use App\Models\Kill;
use App\Models\Place;
use App\Models\PlaceCode;
use App\Services\Board;
use App\Services\Places\PlaceNames;
use App\Services\Places\PlaceRenamer;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Sleep::fake();
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function apiPlace(string $name, string $type, ?string $code = null, string $system = 'Zorya System', array $changes = []): array
{
    return [
        'name' => $name,
        'system' => $system,
        'type' => ['name' => $type],
        'tag' => ['name' => $code],
        'parent' => ['name' => 'Zorya'],
        'child_count' => 0,
        'hide_in_starmap' => false,
        'version' => '9.9.9-LIVE.1',
        ...$changes,
    ];
}

/**
 * @param  list<mixed>  $places
 */
function placePage(array $places, mixed $lastPage = 1): mixed
{
    return Http::response(['data' => $places, 'meta' => ['last_page' => $lastPage]]);
}

/**
 * A star system the game did not have when this was written. Its files call it "Oldname".
 *
 * @return list<array<string, mixed>>
 */
function newSystem(): array
{
    return [
        apiPlace('Zorya System', 'SolarSystem', changes: ['hide_in_starmap' => true, 'parent' => null]),
        apiPlace('Zorya', 'Star', 'Zorya', changes: ['parent' => null]),
        apiPlace('Zorya I', 'Planet', 'Oldname1'),
        apiPlace('Polunin', 'Moon', 'oldname1a', changes: ['parent' => ['name' => 'Zorya I']]),
        apiPlace('Kestrel Landing', 'LandingZone', 'KestrelLanding', changes: ['parent' => ['name' => 'Zorya I']]),
        apiPlace('Quiet Harbor', 'Manmade', changes: ['parent' => ['name' => 'Zorya I']]),
        apiPlace('ZOA-L3 Silver Lantern Station', 'Manmade_VisibleOnInteraction'),
        apiPlace('Stanton Gateway', 'Manmade'),
        apiPlace('Tally Ridge', 'Outpost', 'Oldname1a', changes: ['parent' => ['name' => 'Polunin']]),
    ];
}

/**
 * @return array{0: string|null, 1: string|null}
 */
function nameOf(string $code): array
{
    $name = app(PlaceNames::class)->forCode($code);

    return [$name['system'], $name['place']];
}

it('learns a new star system with its planets, moons, cities and stations', function () {
    Http::fake([
        'api.star-citizen.wiki/*number%5D=1' => placePage(array_slice(newSystem(), 0, 4), 2),
        'api.star-citizen.wiki/*number%5D=2' => placePage(array_slice(newSystem(), 4), 2),
    ]);
    expect(nameOf('OOC_Oldname_1a_Moon')[0])->toBeNull();

    $this->artisan('places:sync')->assertSuccessful();

    expect(nameOf('OOC_Oldname_1a_Moon'))->toBe(['Zorya', 'Polunin'])
        ->and(nameOf('oldname1'))->toBe(['Zorya', 'Zorya I'])
        ->and(nameOf('zorya1a'))->toBe(['Zorya', 'Polunin'])
        ->and(nameOf('zorya4'))->toBe(['Zorya', 'Zorya 4'])
        ->and(nameOf('oldname1_l2'))->toBe(['Zorya', 'Zorya I L2'])
        ->and(nameOf('Hospital_Oldname1_KestrelLanding'))->toBe(['Zorya', 'Kestrel Landing'])
        ->and(nameOf('Oldname1_QuietHarbor'))->toBe(['Zorya', 'Quiet Harbor'])
        ->and(nameOf('Oldname1a_TallyRidge'))->toBe(['Zorya', 'Tally Ridge'])
        ->and(nameOf('RR_ZOA_L3'))->toBe(['Zorya', 'ZOA-L3 Silver Lantern Station'])
        ->and(nameOf('RR_JP_OldnameStanton'))->toBe(['Zorya', 'Stanton Gateway'])
        ->and(nameOf('RR_JP_StantonOldname'))->toBe(['Stanton', 'Zorya Gateway'])
        ->and(nameOf('Oldname2_BrandNewThing'))->toBe(['Zorya', 'Brand New Thing']);

    $telemetry = fn (array ...$levels): array => array_slice(app(PlaceNames::class)->resolve([
        'source' => 'telemetry', 'hierarchy' => array_map(fn (array $level): array => array_combine(['id', 'name'], $level), $levels),
    ]), 0, 2);
    expect($telemetry(['x1', 'Zorya System'], ['x2', 'quiet harbor']))->toBe(['system' => 'Zorya', 'place' => 'Quiet Harbor'])
        ->and($telemetry(['Oldname', 'Заря'], ['Oldname1a', 'Полунин']))->toBe(['system' => 'Zorya', 'place' => 'Polunin']);

    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => $request->hasHeader('User-Agent', config('killboard.user_agent'))
        && str_starts_with($request->url(), config('killboard.places.api_url').'?page%5Bsize%5D=200'));
    Sleep::assertSleptTimes(1);
});

it('leaves out rocks, stand-ins and names that do not tell which place is meant', function () {
    Http::fake(['api.star-citizen.wiki/*' => placePage([
        apiPlace('Quiet Harbor', 'Manmade'),
        apiPlace('Quiet Harbor', 'Manmade', changes: ['hide_in_starmap' => true]),
        apiPlace('RAB-EXAMPLE', 'Asteroid_ValidQT', 'RegionA'),
        apiPlace('Rock 17', 'Asteroid'),
        apiPlace('Rock 18', 'Asteroid_ValidQT', changes: ['hide_in_starmap' => true]),
        apiPlace('<= UNINITIALIZED =>', 'Manmade'),
        apiPlace('Nowhere', 'Planet', 'Nowhere1', '<= UNINITIALIZED =>'),
        apiPlace("WIP\u{A0}Refinery_0001", 'Manmade'),
        apiPlace('R R P1 L4', 'Manmade_VisibleOnInteraction'),
        apiPlace('Oldname2 M Trdp 01', 'Outpost'),
        apiPlace('Contested Zone', 'LandingZone', changes: ['parent' => ['name' => 'Quiet Harbor']]),
        apiPlace('Contested Zone', 'LandingZone', changes: ['parent' => ['name' => 'Loud Harbor']]),
        ['name' => 'No type', 'system' => 'Zorya System'],
        apiPlace(str_repeat('x', 200), 'Outpost'),
        ['name' => ['an array'], 'system' => 7, 'type' => 'Planet', 'tag' => 'x'],
        'not even a place',
    ])]);

    $this->artisan('places:sync')->assertSuccessful();

    expect(Place::query()->orderBy('name')->pluck('name')->all())->toBe(['Quiet Harbor', 'RAB-EXAMPLE'])
        ->and(PlaceCode::query()->whereNotIn('system', config('places.systems'))->pluck('code')->all())->toBe(['zorya'])
        ->and(PlaceCode::query()->whereNotNull('place')->exists())->toBeFalse();
});

it('finds out whose code it is when several places claim one', function () {
    Http::fake(['api.star-citizen.wiki/*' => placePage([
        apiPlace('Grey', 'Planet', 'Zorya4'),
        apiPlace('Vesna', 'Planet', 'Zorya4', changes: ['child_count' => 12]),
        apiPlace('Vesna Port', 'Manmade', 'Zorya4', changes: ['child_count' => 90]),
        // The planet itself has no name yet.
        apiPlace('<= UNINITIALIZED =>', 'Planet', 'Zorya5'),
        apiPlace('Lonely Port', 'Manmade', 'Zorya5'),
        // An area two stations share.
        apiPlace('North Port', 'Manmade', 'RimSector', changes: ['child_count' => 3]),
        apiPlace('South Port', 'Manmade', 'RimSector'),
        // A city and its suburb.
        apiPlace('Old Town', 'LandingZone', 'OldTown'),
        apiPlace('Old Town Docks', 'LandingZone', 'OldTown', changes: ['child_count' => 3]),
        // A planet with the code of another star system.
        apiPlace('Stray', 'Planet', 'Stanton7'),
    ])]);

    $this->artisan('places:sync')->assertSuccessful();

    expect(nameOf('zorya4'))->toBe(['Zorya', 'Vesna'])
        ->and(nameOf('Zorya4_L1'))->toBe(['Zorya', 'Vesna L1'])
        ->and(nameOf('zorya5'))->toBe(['Zorya', 'Zorya 5'])
        ->and(nameOf('Zorya_RimSector_Thing'))->toBe(['Zorya', 'Rim Sector Thing'])
        ->and(nameOf('Zorya4_OldTown'))->toBe(['Zorya', 'Old Town'])
        ->and(nameOf('Stanton2b'))->toBe(['Stanton', 'Daymar'])
        ->and(nameOf('Stanton_Something'))->toBe(['Stanton', 'Something'])
        ->and(Place::query()->where('name', 'Grey')->exists())->toBeFalse();
});

it('trusts a correction more than the list, and the list more than the names this site started with', function () {
    Http::fake(['api.star-citizen.wiki/*' => placePage([
        apiPlace('Green', 'Planet', 'Stanton4', 'Stanton System'),
        apiPlace('Daymar Prime', 'Moon', 'Stanton2b', 'Stanton System'),
        apiPlace('GRIM HEX', 'Manmade', null, 'Stanton System'),
        apiPlace('Vesna', 'Planet', 'Zorya4'),
    ])]);
    config(['places.corrections.Zorya' => ['zorya4' => 'Vesna Prime'], 'places.stations.Zorya' => ['quietharbor' => 'Quiet Harbour']]);

    $this->artisan('places:sync')->assertSuccessful();

    $telemetry = ['source' => 'telemetry', 'hierarchy' => [['id' => 'a', 'name' => 'Stanton'], ['id' => 'b', 'name' => 'grim hex']]];
    expect(nameOf('Stanton4'))->toBe(['Stanton', 'microTech'])
        ->and(nameOf('Stanton2b'))->toBe(['Stanton', 'Daymar Prime'])
        ->and(nameOf('zorya4'))->toBe(['Zorya', 'Vesna Prime'])
        ->and(nameOf('Zorya4_QuietHarbor_Lobby'))->toBe(['Zorya', 'Quiet Harbour'])
        ->and(nameOf('GrimHEX'))->toBe(['Stanton', 'Grim HEX'])
        ->and(app(PlaceNames::class)->resolve($telemetry)['place'])->toBe('Grim HEX');
});

it('keeps everything when the list breaks half-way, and moves no code', function (mixed $secondPage) {
    Http::fake(['api.star-citizen.wiki/*' => placePage([apiPlace('Vesna', 'Planet', 'Zorya4'), apiPlace('Quiet Harbor', 'Manmade')])]);
    $this->artisan('places:sync')->assertSuccessful();

    Http::swap(new Factory);
    Http::fake([
        '*number%5D=1' => placePage([apiPlace('Grey', 'Planet', 'Zorya4'), apiPlace('Polunin', 'Moon', 'Zorya4a')], 3),
        '*number%5D=2' => $secondPage,
    ]);
    $this->artisan('places:sync')->assertFailed();

    expect(nameOf('zorya4'))->toBe(['Zorya', 'Vesna'])
        ->and(nameOf('zorya4a'))->toBe(['Zorya', 'Polunin'])
        ->and(Place::query()->where('name', 'Quiet Harbor')->exists())->toBeTrue();
})->with([
    'server error' => fn () => Http::response('', 500),
    'other format' => fn () => Http::response('<html>maintenance</html>'),
    'no list' => fn () => Http::response(['data' => 'none', 'meta' => ['last_page' => 3]]),
    'a page number that is none' => fn () => placePage([], '3'),
    'endless' => fn () => placePage([], 100000),
    'no connection' => fn () => Http::failedConnection(),
]);

it('refuses a page that is far too big', function () {
    Http::fake(['api.star-citizen.wiki/*' => Http::response('{"data":[],"meta":{"last_page":1},"x":"'.str_repeat('x', 11 * 1024 * 1024).'"}')]);

    $this->artisan('places:sync')->assertFailed();
});

it('reads no page that is far too big', function () {
    $body = FnStream::decorate(Utils::streamFor(''), [
        'getSize' => fn (): int => 300 * 1024 * 1024,
        '__toString' => fn () => throw new LogicException('This would need more memory than there is.'),
    ]);
    Http::fake(['api.star-citizen.wiki/*' => Create::promiseFor(new Response(200, [], $body))]);

    $this->artisan('places:sync')->expectsOutputToContain('not in the expected form')->assertFailed();
});

it('forgets nothing when the list gets shorter', function () {
    Place::factory()->create(['system' => 'Zorya', 'name' => 'Quiet Harbor']);
    PlaceCode::query()->create(['code' => 'zorya4', 'system' => 'Zorya', 'place' => 'Vesna']);
    Http::fake(['api.star-citizen.wiki/*' => placePage([apiPlace('Loud Harbor', 'Manmade')])]);

    $this->artisan('places:sync')->assertSuccessful();

    expect(Place::query()->count())->toBe(2)->and(nameOf('zorya4'))->toBe(['Zorya', 'Vesna']);
});

it('says so when the list holds nothing it can read, and keeps what it has', function (array $places) {
    Exceptions::fake();
    Place::factory()->create(['system' => 'Zorya', 'name' => 'Quiet Harbor']);
    PlaceCode::query()->create(['code' => 'zorya4', 'system' => 'Zorya', 'place' => 'Vesna']);
    Http::fake(['api.star-citizen.wiki/*' => placePage($places)]);

    $this->artisan('places:sync')->assertFailed();

    Exceptions::assertReported(UnexpectedValueException::class);
    expect(Place::query()->count())->toBe(1)->and(nameOf('zorya4'))->toBe(['Zorya', 'Vesna']);
})->with([
    'empty' => [[]],
    'fields with other names' => [[['title' => 'Vesna', 'star_system' => 'Zorya System', 'kind' => 'Planet']]],
]);

it('follows a station at a Lagrange point to its new name, also twice', function () {
    $kill = Kill::factory()->create(['system' => 'Stanton', 'place' => 'Crusader L2', 'place_code' => 'RR_CRU_L2']);
    $list = fn (string ...$names): array => array_map(fn (string $name): array => apiPlace($name, 'Manmade', null, 'Stanton System'), $names);
    $sync = function (array $places, int $lastPage = 1): void {
        $this->travel(1)->days();
        Http::swap(new Factory);
        Http::fake(['*number%5D=1' => placePage($places, $lastPage), '*number%5D=2' => Http::response('', 500)]);
        $this->artisan('places:sync');
    };

    $sync($list('CRU-L2 First Station'));
    expect($kill->fresh()->place)->toBe('CRU-L2 First Station');

    $sync($list('CRU-L2 Second Station'));
    expect($kill->fresh()->place)->toBe('CRU-L2 Second Station');

    // Half a list does not tell that the second name is gone.
    $sync($list('CRU-L2 First Station'), 2);
    expect($kill->fresh()->place)->toBe('CRU-L2 Second Station');

    $sync($list('CRU-L2 First Station'));
    expect($kill->fresh()->place)->toBe('CRU-L2 First Station');

    // Two at one address at the same time: nobody can tell which one is meant.
    $sync($list('CRU-L2 First Station', 'CRU-L2 Shop'));
    expect($kill->fresh()->place)->toBe('Crusader L2');
});

it('does not move old kills to a new city whose code is an everyday word', function () {
    $kill = Kill::factory()->create(['system' => 'Stanton', 'place' => 'Lorville', 'place_code' => 'Hospital_Stanton1_Lorville']);
    Http::fake(['api.star-citizen.wiki/*' => placePage([apiPlace('Mercy General', 'LandingZone', 'Hospital')])]);

    $this->artisan('places:sync')->assertSuccessful();

    expect($kill->fresh()->place)->toBe('Lorville')
        ->and(nameOf('Zorya_Hospital_Lobby'))->toBe(['Zorya', 'Mercy General']);
});

it('stores the places in the same order whatever the order of the list', function () {
    // Two machines that sync at once would otherwise lock the same rows crosswise; Postgres then ends one of them.
    foreach ([newSystem(), array_reverse(newSystem())] as $places) {
        Http::swap(new Factory);
        Http::fake(['api.star-citizen.wiki/*' => placePage($places)]);
        $this->artisan('places:sync')->assertSuccessful();

        $orders[] = [Place::query()->orderBy('id')->pluck('name_key')->all(), PlaceCode::query()->pluck('code')->sort()->values()->all()];
        Place::query()->delete();
        PlaceCode::query()->delete();
    }

    expect($orders[0])->toBe($orders[1]);
});

it('gives stored kills the names it learned, without touching anything else', function () {
    $this->travelTo('2026-12-03 09:00:00');
    $kill = fn (array $place): Kill => Kill::factory()->create(['system' => null, 'place_source' => 'log', ...$place]);
    $kills = [
        'moon' => $kill(['place' => 'oldname1a', 'place_code' => 'oldname1a']),
        'station' => $kill(['place' => 'Quiet Harbor', 'place_code' => 'QuietHarbor', 'system' => 'Zorya']),
        'telemetry, known code' => $kill(['place' => 'Полунин', 'place_code' => 'Oldname1a', 'place_source' => 'telemetry', 'system' => 'Заря']),
        'telemetry, unknown code' => $kill(['place' => 'Deep Cave', 'place_code' => 'oldname1a_cave_7', 'place_source' => 'telemetry', 'system' => 'Zorya']),
        'telemetry, code that begins like another system' => $kill(['place' => 'Some Mill', 'place_code' => 'Terra_Mills_Thing', 'place_source' => 'telemetry', 'system' => 'Stanton']),
        'telemetry without a code' => $kill(['place' => 'Some Ridge', 'place_code' => null, 'place_source' => 'telemetry', 'system' => 'Zorya']),
        'system from the report' => $kill(['place' => 'Transit Point Example', 'place_code' => 'TransitPoint_Example', 'system' => 'Nyx']),
        'nowhere' => $kill(['place' => null, 'place_code' => null, 'place_source' => null]),
    ];
    $this->travelTo('2026-12-04 05:15:00');
    Http::fake(['api.star-citizen.wiki/*' => placePage(newSystem())]);
    $this->spy(Board::class)->shouldReceive('refresh')->once();

    $this->artisan('places:sync')->expectsOutputToContain('2 kills got a better place name')->assertSuccessful();

    expect(array_map(fn (Kill $kill): array => array_values($kill->fresh()->only('system', 'place')), $kills))->toBe([
        'moon' => ['Zorya', 'Polunin'],
        'station' => ['Zorya', 'Quiet Harbor'],
        'telemetry, known code' => ['Zorya', 'Polunin'],
        'telemetry, unknown code' => ['Zorya', 'Deep Cave'],
        'telemetry, code that begins like another system' => ['Stanton', 'Some Mill'],
        'telemetry without a code' => ['Zorya', 'Some Ridge'],
        'system from the report' => ['Nyx', 'Transit Point Example'],
        'nowhere' => [null, null],
    ])->and($kills['moon']->fresh()->updated_at->toDateTimeString())->toBe('2026-12-03 09:00:00');

    // Nothing is left to change, so the pages keep what they have.
    expect(app(PlaceRenamer::class)->rename())->toBe(0);
});

it('renames more kills than fit in one batch', function () {
    $kill = Kill::factory()->create(['system' => null, 'place' => 'oldname1a', 'place_code' => 'oldname1a']);
    $row = (array) DB::table('kills')->where('id', $kill->id)->first();
    unset($row['id']);
    foreach (array_chunk(range(1, 1100), 50) as $numbers) {
        DB::table('kills')->insert(array_map(fn (int $number): array => [...$row, 'vehicle_id' => (string) $number], $numbers));
    }
    PlaceCode::query()->create(['code' => 'oldname1a', 'system' => 'Zorya', 'place' => 'Polunin']);

    expect(app(PlaceRenamer::class)->rename())->toBe(1101)
        ->and(Kill::query()->where(['system' => 'Zorya', 'place' => 'Polunin'])->count())->toBe(1101);
});

it('notices at once what another process stored, and reads little for it', function () {
    $names = app(PlaceNames::class);
    $place = ['source' => 'log', 'body' => 'oldname1a', 'station' => 'RR_ZOA_L9', 'at_station' => true];
    expect($names->resolve(['source' => 'log', 'body' => 'oldname1a'])['place'])->toBe('oldname1a');

    Place::factory()->count(30)->create(['system' => 'Zorya']);
    PlaceCode::query()->create(['code' => 'oldname1a', 'system' => 'Zorya', 'place' => 'Polunin']);
    $queries = 0;
    $loaded = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    Place::retrieved(function () use (&$loaded): void {
        $loaded++;
    });

    expect($names->resolve($place))->toBe(['system' => 'Zorya', 'place' => 'RR ZOA L9', 'place_code' => 'RR_ZOA_L9', 'place_source' => 'log'])
        ->and($names->resolve(['source' => 'log', 'body' => 'oldname1a'])['place'])->toBe('Polunin')
        ->and($queries)->toBeLessThanOrEqual(6)
        ->and($loaded)->toBe(0);
});

it('runs every night, and soon after the first start', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => str_contains((string) $event->command, 'places:sync'));
    $due = fn (): array => $events->filter(fn (Event $event): bool => $event->filtersPass(app()))->map->expression->values()->all();

    expect($due())->toBe(['15 5 * * *', '*/15 * * * *']);

    Place::factory()->create();
    expect($due())->toBe(['15 5 * * *']);
});

it('applies a correction to stored kills within a quarter of an hour after a deploy', function () {
    $kill = Kill::factory()->create(['system' => 'Pyro', 'place' => 'Pyro I L4', 'place_code' => 'RR_P1_L4']);
    $event = collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event): bool => $event->description === RenameKillPlaces::class);
    app(PlaceRenamer::class)->rename();

    expect($event->expression)->toBe('*/15 * * * *')->and($event->filtersPass(app()))->toBeFalse();

    config(['places.stations.Pyro.rr_p1_l4' => 'Corrected Station']);
    expect($event->filtersPass(app()))->toBeTrue();
    $event->run(app());

    expect($kill->fresh()->place)->toBe('Corrected Station')->and($event->filtersPass(app()))->toBeFalse();
});
