<?php

use App\Services\Places\PlaceNames;
use App\Services\Places\PlaceText;

/**
 * @param  array<string, mixed>  $place
 * @return array{0: string|null, 1: string|null}
 */
function systemAndPlace(array $place): array
{
    $found = app(PlaceNames::class)->resolve(['source' => 'log', ...$place]);

    return [$found['system'], $found['place']];
}

it('names planets and moons', function (string $code, string $system, string $name) {
    expect(systemAndPlace(['body' => $code]))->toBe([$system, $name]);
})->with([
    ['OOC_Stanton_2b_Daymar', 'Stanton', 'Daymar'],
    ['OOC_Stanton_3_ArcCorp', 'Stanton', 'ArcCorp'],
    ['OOC_Stanton_4_Microtech', 'Stanton', 'microTech'],
    ['OOC_Stanton_1d_Ita', 'Stanton', 'Ita'],
    ['Stanton2c', 'Stanton', 'Yela'],
    ['pyro1', 'Pyro', 'Pyro I'],
    ['pyro2', 'Pyro', 'Monox'],
    ['pyro3', 'Pyro', 'Bloom'],
    ['pyro4', 'Pyro', 'Pyro IV'],
    ['pyro5', 'Pyro', 'Pyro V'],
    ['pyro5a', 'Pyro', 'Ignis'],
    ['pyro5f', 'Pyro', 'Vuur'],
    ['PYRO6', 'Pyro', 'Terminus'],
    ['pyro2_l4', 'Pyro', 'Monox L4'],
    ['nyx1', 'Nyx', 'Nyx I'],
    ['pyro9', 'Pyro', 'Pyro 9'],
    'contains the code of Hurston' => ['Stanton10', 'Stanton', 'Stanton 10'],
    'near a planet nobody knows yet' => ['castra2_l4', 'Castra', 'Castra 2 L4'],
]);

it('names stations and cities', function (string $code, string $system, string $name) {
    expect(systemAndPlace(['station' => $code, 'at_station' => true]))->toBe([$system, $name]);
})->with([
    ['Stanton3_Area18', 'Stanton', 'Area18'],
    ['Stanton1_Lorville', 'Stanton', 'Lorville'],
    ['Stanton2_Orison', 'Stanton', 'Orison'],
    ['Stanton4_NewBabbage', 'Stanton', 'New Babbage'],
    ['Hospital_Stanton1_Lorville', 'Stanton', 'Lorville'],
    ['GrimHEX', 'Stanton', 'Grim HEX'],
    ['Nyx_Levski', 'Nyx', 'Levski'],
    ['RR_ARC_LEO', 'Stanton', 'Baijini Point'],
    ['RR_HUR_LEO', 'Stanton', 'Everus Harbor'],
    ['RR_CRU_LEO', 'Stanton', 'Seraphim Station'],
    ['RR_MIC_LEO', 'Stanton', 'Port Tressler'],
    ['RR_HUR_L1', 'Stanton', 'HUR-L1 Green Glade Station'],
    ['RR_CRU_L2', 'Stanton', 'Crusader L2'],
    ['RR_P2_L4', 'Pyro', 'Checkmate'],
    ['RR_P2_L4_CLINIC', 'Pyro', 'Checkmate'],
    ['ContestedZone_RR_P3_LEO', 'Pyro', 'Orbituary'],
    ['RR_P6_LEO', 'Pyro', 'Ruin Station'],
    ['RR_P5_L4', 'Pyro', "Rod's Fuel 'N Supplies"],
    ['RR_P1_L4', 'Pyro', 'Pyro I L4'],
    ['RR_JP_StantonPyro', 'Stanton', 'Pyro Gateway'],
    ['RR_JP_PyroNyx', 'Pyro', 'Nyx Gateway'],
    ['RR_JP_StantonMagnus', 'Stanton', 'Nyx Gateway'],
    ['RR_JP_NyxCastra', 'Nyx', 'Stanton Gateway'],
    ['RR_JP_StantonTerra', 'Stanton', 'Terra Gateway'],
    ['RR_JP_StantonPyro_Hub', 'Stanton', 'Pyro Gateway'],
]);

it('gives unknown codes a readable name', function (string $code, ?string $system, string $name) {
    expect(systemAndPlace(['station' => $code, 'at_station' => true]))->toBe([$system, $name])
        ->and($name)->not->toContain('_');
})->with([
    ['Stanton2b_ShubinMining_SCD1', 'Stanton', 'Shubin Mining SCD1'],
    ['AsteroidClusterBase_Pyro_Dungeon_001', 'Pyro', 'Asteroid Cluster Base Pyro Dungeon 001'],
    ['TransitPoint_Example_Alpha_900000000103', null, 'Transit Point Example Alpha'],
    ['RR_XYZ_L1', null, 'RR XYZ L1'],
    ['Pyro_SomeNewPlace', 'Pyro', 'Some New Place'],
    'contains the code of a rest stop, 1' => ['XRR_P1_L2', null, 'XRR P1 L2'],
    'contains the code of a rest stop, 2' => ['RR_P1_L22', null, 'RR P1 L22'],
    'contains the code of a planet' => ['Stanton10_SomeMine', 'Stanton', 'Some Mine'],
]);

it('prefers the station only when the ship was there', function () {
    $place = ['body' => 'OOC_Stanton_2b_Daymar', 'station' => 'RR_CRU_LEO'];

    expect(systemAndPlace([...$place, 'at_station' => true]))->toBe(['Stanton', 'Seraphim Station'])
        ->and(systemAndPlace([...$place, 'at_station' => false]))->toBe(['Stanton', 'Daymar'])
        ->and(systemAndPlace(['body' => null, 'station' => 'RR_CRU_LEO', 'at_station' => false]))->toBe(['Stanton', 'Seraphim Station'])
        ->and(systemAndPlace(['body' => 'nyx1', 'station' => null, 'at_station' => true]))->toBe(['Nyx', 'Nyx I']);
});

it('keeps the code it used', function () {
    expect(app(PlaceNames::class)->resolve(['source' => 'log', 'body' => 'nyx1', 'station' => 'RR_JP_NyxCastra', 'at_station' => false]))
        ->toBe(['system' => 'Nyx', 'place' => 'Nyx I', 'place_code' => 'nyx1', 'place_source' => 'log']);
});

it('leaves the number of one single object out of the code', function () {
    $code = fn (string $code): ?string => app(PlaceNames::class)->resolve(['source' => 'log', 'body' => $code])['place_code'];

    expect($code('TransitPoint_Example_900000000103'))->toBe('TransitPoint_Example')
        ->and($code('TransitPoint_900000000103_Alpha'))->toBe('TransitPoint_Alpha')
        ->and($code('AsteroidClusterBase_Pyro_Dungeon_001'))->toBe('AsteroidClusterBase_Pyro_Dungeon_001')
        ->and($code('900000000103'))->toBeNull();
});

it('keeps names and codes within the width of their columns, whatever letters they have', function () {
    // In lower case this letter is two, in plain letters the other one is three.
    expect(mb_strlen(PlaceText::key(str_repeat('İ', PlaceText::MAX_NAME))))->toBe(80)
        ->and(strlen(PlaceText::word(str_repeat('щ', 64))))->toBe(96);
});

it('takes the system from the body when the station code does not tell', function () {
    expect(systemAndPlace(['body' => 'nyx1', 'station' => 'TransitPoint_Example_Alpha', 'at_station' => true]))
        ->toBe(['Nyx', 'Transit Point Example Alpha']);
});

it('does not believe a name just because one report shows it', function () {
    expect(systemAndPlace(['station' => 'RR_JP_NyxCastra', 'station_name' => 'Something Else', 'at_station' => true]))
        ->toBe(['Nyx', 'Stanton Gateway'])
        ->and(systemAndPlace(['station' => 'Stanton9_New_Thing', 'station_name' => "Kel's Rest", 'at_station' => true]))
        ->toBe(['Stanton', 'New Thing']);
});

it('reads the place from the telemetry', function (array $names, ?string $system, ?string $place) {
    $hierarchy = array_map(fn (string $name): array => ['id' => 'id_'.strtolower($name), 'name' => $name], $names);
    $found = app(PlaceNames::class)->resolve(['source' => 'telemetry', 'hierarchy' => $hierarchy]);

    expect($found['system'])->toBe($system)
        ->and($found['place'])->toBe($place)
        ->and($found['place_source'])->toBe('telemetry');
})->with([
    'planet and moon' => [['Stanton', 'Crusader', 'Daymar'], 'Stanton', 'Daymar'],
    'long system name' => [['Pyro System', 'Monox', 'Checkmate'], 'Pyro', 'Checkmate'],
    'empty last level' => [['Stanton', 'Hurston', ''], 'Stanton', 'Hurston'],
    'system only' => [['Nyx'], 'Nyx', null],
    'unknown system' => [['Somewhere New', 'Rock'], 'Somewhere New', 'Rock'],
    'unknown system with its long name' => [['Somewhere New System', 'Big Rock', 'Small Rock'], 'Somewhere New', 'Small Rock'],
    'unknown system only' => [['Somewhere New'], 'Somewhere New', null],
    'system left out' => [['Crusader', 'Daymar'], 'Stanton', 'Daymar'],
    'one known place' => [['Daymar'], 'Stanton', 'Daymar'],
    'name with an ampersand' => [['Pyro', 'Dudley & Daughters'], 'Pyro', 'Dudley & Daughters'],
    'signs instead of a name' => [['Pyro', '..'], 'Pyro', null],
    'system in other letters that look the same' => [["St\u{0430}nton", 'daymar'], 'Stanton', 'Daymar'],
]);

it('reads the telemetry of a game in another language by its codes', function () {
    $resolve = fn (array $hierarchy): array => array_slice(app(PlaceNames::class)->resolve(['source' => 'telemetry', 'hierarchy' => $hierarchy]), 0, 2);

    expect($resolve([['id' => 'Stanton', 'name' => '斯坦顿'], ['id' => 'Stanton2b', 'name' => '戴玛尔']]))->toBe(['system' => 'Stanton', 'place' => 'Daymar'])
        ->and($resolve([['id' => '1', 'name' => '斯坦顿'], ['id' => 'Stanton2', 'name' => '十字军'], ['id' => '2', 'name' => 'Kleiner Fels']]))
        ->toBe(['system' => 'Stanton', 'place' => 'Kleiner Fels']);
});

it('falls back to the log when the telemetry names nothing', function () {
    expect(app(PlaceNames::class)->resolve(['source' => 'telemetry', 'hierarchy' => [], 'body' => 'pyro3']))
        ->toBe(['system' => 'Pyro', 'place' => 'Bloom', 'place_code' => 'pyro3', 'place_source' => 'log']);
});

it('names the star system when nothing else is known', function (string $sent, string $system) {
    $nowhere = ['body' => null, 'station' => null, 'station_name' => null, 'at_station' => false, 'jurisdiction' => 'Ungoverned'];

    expect(app(PlaceNames::class)->resolve(['source' => 'log', 'system' => $sent, ...$nowhere]))
        ->toBe(['system' => $system, 'place' => null, 'place_code' => $sent, 'place_source' => 'log']);
})->with([
    ['Pyro', 'Pyro'],
    ['stanton', 'Stanton'],
    'a system nobody knows yet' => ['Castra', 'Castra'],
]);

it('believes the code of a station more than the star system the app remembered', function () {
    expect(systemAndPlace(['system' => 'Pyro', 'station' => 'RR_HUR_LEO', 'at_station' => true]))->toBe(['Stanton', 'Everus Harbor'])
        ->and(systemAndPlace(['system' => 'Pyro', 'body' => 'nyx1']))->toBe(['Nyx', 'Nyx I'])
        ->and(systemAndPlace(['system' => 'Pyro', 'station' => 'TransitPoint_Example_Alpha', 'at_station' => true]))->toBe(['Pyro', 'Transit Point Example Alpha']);
});

it('says nothing when nothing is known', function (?array $place) {
    expect(app(PlaceNames::class)->resolve($place))
        ->toBe(['system' => null, 'place' => null, 'place_code' => null, 'place_source' => null]);
})->with([
    'no place' => [null],
    'empty' => [[]],
    'only empty fields' => [['source' => 'log', 'body' => null, 'station' => null, 'station_name' => null, 'at_station' => false]],
    'only a jurisdiction' => [['source' => 'log', 'body' => null, 'station' => null, 'station_name' => null, 'at_station' => false, 'hierarchy' => [], 'jurisdiction' => 'UEE']],
    'wrong types' => [['source' => 'telemetry', 'hierarchy' => 'Stanton', 'body' => ['x'], 'station' => 12]],
    'signs only' => [['source' => 'log', 'body' => '///', 'system' => '...']],
    'a system of the wrong type' => [['source' => 'log', 'system' => ['Pyro']]],
]);
