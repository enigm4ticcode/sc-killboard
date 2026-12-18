<?php

use App\Enums\ShipKind;
use App\Jobs\SyncShip;
use App\Models\Ship;
use App\Services\Ships\ShipCatalog;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

it('finds a known ship whatever the case', function () {
    $ship = Ship::factory()->create(['class_name' => 'AEGS_Gladius']);

    expect(app(ShipCatalog::class)->forClassName('aegs_GLADIUS')->id)->toBe($ship->id)
        ->and(Ship::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('creates an unknown ship with a readable name and looks up the rest in the background', function (string $className, string $name, ?string $code) {
    $ship = app(ShipCatalog::class)->forClassName($className);

    expect($ship->name)->toBe($name)
        ->and($ship->manufacturer_code)->toBe($code)
        ->and($ship->kind)->toBe(ShipKind::Ship)
        ->and($ship->fresh()->details_synced_at)->toBeNull();
    Queue::assertPushed(SyncShip::class, fn (SyncShip $job): bool => $job->ship->is($ship));
})->with([
    ['AEGS_Gladius_Dunlevy', 'Gladius Dunlevy', 'AEGS'],
    ['KRIG_L22_AlphaWolf', 'L22 Alpha Wolf', 'KRIG'],
    ['ORIG_890Jump', '890 Jump', 'ORIG'],
    ['RSI_Mantis', 'Mantis', 'RSI'],
    ['Something_New', 'Something New', null],
    ['ODD', 'ODD', null],
]);

it('knows the manufacturer from other ships', function () {
    Ship::factory()->create(['class_name' => 'AEGS_Gladius', 'manufacturer_code' => 'AEGS', 'manufacturer_name' => 'Aegis Dynamics']);

    expect(app(ShipCatalog::class)->forClassName('AEGS_Gladius_Dunlevy')->manufacturer_name)->toBe('Aegis Dynamics');
});

it('asks about a new ship once, and only after its kill was really saved', function () {
    app(ShipCatalog::class)->forClassName('TEST_One');
    app(ShipCatalog::class)->forClassName('test_one');

    Queue::assertPushedTimes(SyncShip::class, 1);
    Queue::assertPushed(SyncShip::class, fn (SyncShip $job): bool => $job->afterCommit === true);
});

it('links variants to the longest base name', function () {
    $ids = [];
    foreach (['ANVL_Asgard', 'ANVL_Asgard_Collector_Military', 'ANVL_AsgardX', 'RSI_Taurus', 'RSI_Taurus_GS', 'rsi_taurus_gs_Military', 'TEST_Alone'] as $className) {
        $ids[$className] = Ship::factory()->create(['class_name' => $className])->id;
    }
    Ship::query()->whereKey($ids['TEST_Alone'])->update(['base_ship_id' => $ids['ANVL_Asgard']]);

    app(ShipCatalog::class)->linkVariants();

    expect(Ship::query()->pluck('base_ship_id', 'class_name')->all())->toEqual([
        'ANVL_Asgard' => null,
        'ANVL_Asgard_Collector_Military' => $ids['ANVL_Asgard'],
        'ANVL_AsgardX' => null,
        'RSI_Taurus' => null,
        'RSI_Taurus_GS' => $ids['RSI_Taurus'],
        'rsi_taurus_gs_Military' => $ids['RSI_Taurus_GS'],
        'TEST_Alone' => null,
    ]);
});

it('lists class names that go by one name as one ship, the shortest class name standing for all', function () {
    $ids = collect([
        ['ANVL_Carrack_BIS2950', 'Carrack', 'ANVL'], ['ANVL_Carrack', 'carrack', 'ANVL'], ['ANVL_Carrack_Expedition', 'Carrack Expedition', 'ANVL'],
        ['GAMA_Syulen_Exec_Military', 'Syulen PYAM Exec', 'GAMA'], ['GAMA_Syulen_Exec_Stealth', 'Syulen PYAM Exec', 'GAMA'],
        ['TEST_Carrack', 'Carrack', 'TEST'], ['Nameless_One', 'Stub', null], ['Nameless_Other', 'Stub', null],
    ])->mapWithKeys(fn (array $ship): array => [$ship[0] => Ship::factory()->create([
        'class_name' => $ship[0], 'name' => $ship[1], 'manufacturer_code' => $ship[2],
    ])->id]);
    // Left over from an earlier look: it has to go.
    Ship::query()->whereKey($ids['ANVL_Carrack_Expedition'])->update(['listed_as_id' => $ids['ANVL_Carrack']]);

    app(ShipCatalog::class)->linkSameNames();

    expect(Ship::query()->pluck('listed_as_id', 'class_name')->all())->toEqual([
        'ANVL_Carrack_BIS2950' => $ids['ANVL_Carrack'],
        'ANVL_Carrack' => null,
        'ANVL_Carrack_Expedition' => null,
        'GAMA_Syulen_Exec_Military' => $ids['GAMA_Syulen_Exec_Stealth'],
        'GAMA_Syulen_Exec_Stealth' => null,
        'TEST_Carrack' => null,
        'Nameless_One' => null,
        'Nameless_Other' => $ids['Nameless_One'],
    ]);
});

it('lists a ship on its own again when the wiki gives it a name of its own', function () {
    $carrack = Ship::factory()->create(['class_name' => 'ANVL_Carrack', 'name' => 'Carrack', 'manufacturer_code' => 'ANVL']);
    $paint = Ship::factory()->create(['class_name' => 'ANVL_Carrack_BIS2950', 'name' => 'Carrack', 'manufacturer_code' => 'ANVL']);
    $catalog = app(ShipCatalog::class);
    $catalog->linkSameNames();

    expect($paint->refresh()->listed_as_id)->toBe($carrack->id);

    $catalog->update(['class_name' => 'ANVL_Carrack_BIS2950', 'name' => 'Carrack Best in Show 2950']);
    $catalog->linkSameNames();

    expect($paint->refresh()->listed_as_id)->toBeNull();
});

it('asks about a limited number of unknown ships in a day', function () {
    config()->set('killboard.ships.lookups_per_day', 2);

    foreach (range(1, 4) as $number) {
        app(ShipCatalog::class)->forClassName("TEST_Made_Up_{$number}");
    }

    Queue::assertPushedTimes(SyncShip::class, 2);
    expect(Ship::query()->count())->toBe(4);
});
