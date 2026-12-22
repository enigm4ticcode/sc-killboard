<?php

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

beforeEach(fn () => $this->withoutVite());

/**
 * @return list<string>
 */
function foundPilots(string $query): array
{
    return array_column(test()->get('/search?'.http_build_query(['q' => $query]))->assertOk()->inertiaProps('pilots'), 'name');
}

it('finds pilots, those that start with the text first', function () {
    foreach (['Best_Vex', 'vexing', 'Sample_VEX', 'Vex', 'Other'] as $name) {
        Player::factory()->create(['name' => $name]);
    }

    expect(foundPilots('vEx'))->toBe(['Vex', 'vexing', 'Best_Vex', 'Sample_VEX']);
});

it('finds organizations by name and short id', function () {
    Organization::factory()->create(['spectrum_id' => 'TESTORG', 'name' => 'Sample Pilots']);
    Organization::factory()->create(['spectrum_id' => 'OTHER', 'name' => 'The Testers']);
    Organization::factory()->create(['spectrum_id' => 'NOPE', 'name' => 'Nobody']);

    $this->get('/search?q=test')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Search', false)
        ->where('query', 'test')
        ->has('organizations', 2)
        ->where('organizations.0.sid', 'TESTORG')
        ->where('organizations.1.sid', 'OTHER'));
});

it('takes wildcards literally', function (string $query, array $expected) {
    foreach (['A_Pilot', 'ABPilot', 'Plain'] as $name) {
        Player::factory()->create(['name' => $name]);
    }

    expect(foundPilots($query))->toBe($expected);
})->with([['a_', ['A_Pilot']], ['%%', []], ['!_', []], ["a'", []], ['a\\', []]]);

it('finds nothing for too little text', function (string $query) {
    Player::factory()->create(['name' => 'Aa']);

    $this->get("/search{$query}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('pilots', [])->where('organizations', [])->where('ships', [])->where('places', []));
})->with(['', '?q=', '?q=a', '?q=%20a%20', '?q[]=aa', '?q=%00%00', '?q=%FF%FF']);

it('shows the first 24 of a kind and says when there are more', function () {
    Player::factory()->count(24)->create();
    foreach (range(1, 25) as $number) {
        Organization::factory()->create(['name' => "Pilot_Wing {$number}"]);
    }

    $this->get('/search?q=pilot_')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('pilots', 24)->has('organizations', 24)->where('cut', ['organizations']));
});

it('finds ships and places', function () {
    Ship::factory()->create(['name' => 'Gladius', 'class_name' => 'AEGS_Gladius']);
    Ship::factory()->create(['name' => 'Arrow']);
    Kill::factory()->count(2)->create(['system' => 'Pyro', 'place' => 'Gladstone Outpost']);
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);

    // Unconfirmed, like most kills: the place has a page all the same.
    Kill::factory()->unconfirmed()->create(['system' => 'Stanton', 'place' => 'Yela']);

    $this->get('/search?q=GLAD')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('ships', 1)
        ->where('ships.0.url', '/ships/AEGS_Gladius')
        ->where('places', [['system' => 'Pyro', 'place' => 'Gladstone Outpost', 'url' => '/systems/Pyro/Gladstone%20Outpost', 'kills' => 2]]));
    expect(array_column($this->get('/search?q=pyro')->inertiaProps('places'), 'place'))->toBe(['Pyro', 'Gladstone Outpost', 'Ruin Station'])
        ->and(array_column($this->get('/search?q=yela')->inertiaProps('places'), 'url'))->toBe(['/systems/Stanton/Yela']);
});

it('finds a star system by its name, also when no place in it is known', function () {
    Kill::factory()->unconfirmed()->count(2)->create(['system' => 'Pyro', 'place' => null]);
    Kill::factory()->testServer()->create(['system' => 'Pyro', 'place' => null]);

    $pyro = [['system' => 'Pyro', 'place' => 'Pyro', 'url' => '/systems/Pyro', 'kills' => 2]];

    expect($this->get('/search?q=pyro')->inertiaProps('places'))->toBe($pyro);
    $this->getJson('/search/suggestions?q=pyr')->assertJsonPath('places', $pyro);
});

it('finds a ship once, however many class names go by its name', function () {
    $carrack = Ship::factory()->create(['class_name' => 'ANVL_Carrack', 'name' => 'Carrack']);
    Ship::factory()->create(['class_name' => 'ANVL_Carrack_BIS2950', 'name' => 'Carrack', 'listed_as_id' => $carrack->id]);

    expect(array_column($this->get('/search?q=carrack')->inertiaProps('ships'), 'url'))->toBe(['/ships/ANVL_Carrack']);
    $this->getJson('/search/suggestions?q=carr')->assertJsonPath('ships.*.url', ['/ships/ANVL_Carrack']);
});

it('lists the first five of each kind under the search box', function () {
    foreach (range(1, 7) as $number) {
        Player::factory()->create(['name' => "Pilot_{$number}"]);
    }
    Organization::factory()->create(['spectrum_id' => 'PILOTS', 'name' => 'Sample Pilots']);
    Ship::factory()->create(['name' => 'Pilot Trainer', 'class_name' => 'TEST_Pilot_Trainer']);
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Pilot Rest']);

    $this->getJson('/search/suggestions?q=pilot')->assertOk()
        ->assertJsonPath('pilots.*.name', ['Pilot_1', 'Pilot_2', 'Pilot_3', 'Pilot_4', 'Pilot_5'])
        ->assertJsonPath('organizations.0.sid', 'PILOTS')
        ->assertJsonPath('ships.0.url', '/ships/TEST_Pilot_Trainer')
        ->assertJsonPath('places.0.url', '/systems/Pyro/Pilot%20Rest');
});

it('lists nothing under the search box for too little text', function (string $query) {
    Player::factory()->create(['name' => 'Aa']);

    $this->getJson("/search/suggestions{$query}")->assertOk()
        ->assertExactJson(['pilots' => [], 'organizations' => [], 'ships' => [], 'places' => []]);
})->with(['', '?q=a', '?q[]=aa', '?q=%00%00']);

it('stops answering somebody who asks for the list too often', function () {
    foreach (range(1, 120) as $request) {
        $this->getJson('/search/suggestions?q=aa')->assertOk();
    }

    $this->getJson('/search/suggestions?q=aa')->assertTooManyRequests();
});

it('finds a place despite a typing mistake', function (string $query, array $expected) {
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);
    Kill::factory()->count(2)->create(['system' => 'Stanton', 'place' => 'Grim HEX']);
    Kill::factory()->count(3)->create(['system' => 'Stanton', 'place' => 'Daymar']);

    expect(array_column($this->get('/search?'.http_build_query(['q' => $query]))->inertiaProps('places'), 'place'))->toBe($expected);
})->with([
    'a letter left out' => ['daymr', ['Daymar']],
    'two letters in the wrong order' => ['dayamr', ['Daymar']],
    'two mistakes in a short text' => ['dagmor', []],
    'written as one word' => ['grimhex', ['Grim HEX']],
    'one word of the name' => ['ruiin', ['Ruin Station']],
    'the whole name' => ['ruin statoin', ['Ruin Station']],
    'the system, then its deadliest place' => ['stantn', ['Stanton', 'Daymar', 'Grim HEX']],
    'too far from any name' => ['hurston', []],
    'too short to guess' => ['dym', []],
    'a name that contains the text wins' => ['ruin', ['Ruin Station']],
]);

describe('on Postgres', function () {
    beforeEach(function () {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only Postgres finds names that are close to the text.');
        }
    });

    it('finds a pilot, an organization and a ship despite a typing mistake', function () {
        Player::factory()->create(['name' => 'Sample_Pilot']);
        Player::factory()->create(['name' => 'Somebody_Else']);
        Organization::factory()->create(['spectrum_id' => 'TESTORG', 'name' => 'Sample Pilots']);
        Organization::factory()->create(['spectrum_id' => 'OTHER', 'name' => 'Nobody']);
        Ship::factory()->create(['name' => 'Carrack', 'class_name' => 'ANVL_Carrack']);
        Ship::factory()->create(['name' => 'Carrack Expedition', 'class_name' => 'ANVL_Carrack_Expedition']);
        Ship::factory()->create(['name' => 'Gladius', 'class_name' => 'AEGS_Gladius']);

        expect(foundPilots('sampel_pilot'))->toBe(['Sample_Pilot']);
        expect(array_column($this->get('/search?q=testogr')->inertiaProps('organizations'), 'sid'))->toBe(['TESTORG']);
        expect(array_column($this->get('/search?q=sampel+pilots')->inertiaProps('organizations'), 'sid'))->toBe(['TESTORG']);
        expect(array_column($this->get('/search?q=carack')->inertiaProps('ships'), 'url'))->toBe(['/ships/ANVL_Carrack', '/ships/ANVL_Carrack_Expedition']);
        expect(array_column($this->get('/search?q=gladuis')->inertiaProps('ships'), 'url'))->toBe(['/ships/AEGS_Gladius']);
    });

    it('lists a pilot and a ship under the search box despite a typing mistake', function () {
        Player::factory()->create(['name' => 'Sample_Pilot']);
        Ship::factory()->create(['name' => 'Carrack', 'class_name' => 'ANVL_Carrack']);
        Ship::factory()->create(['name' => 'Gladius', 'class_name' => 'AEGS_Gladius']);

        $this->getJson('/search/suggestions?q=sampel_pilot')->assertOk()->assertJsonPath('pilots.*.name', ['Sample_Pilot']);
        $this->getJson('/search/suggestions?q=carack')->assertOk()
            ->assertJsonPath('ships.*.url', ['/ships/ANVL_Carrack'])
            ->assertJsonPath('pilots', []);
    });

    it('prefers names that contain the text, then names with the fewest mistakes', function () {
        Player::factory()->create(['name' => 'Sample_Pilots']);
        Player::factory()->create(['name' => 'Sample_Pilot']);
        Player::factory()->create(['name' => 'Somebody']);

        expect(foundPilots('sample_pilots'))->toBe(['Sample_Pilots']);
        expect(foundPilots('sampel_pilot'))->toBe(['Sample_Pilot', 'Sample_Pilots']);
        expect(foundPilots('sampel_pilotss'))->toBe(['Sample_Pilots']);
    });

    it('finds nothing close for short or unrelated text', function (string $query) {
        Player::factory()->create(['name' => 'Sample_Pilot']);
        Ship::factory()->create(['name' => 'Carrack']);

        $this->get('/search?'.http_build_query(['q' => $query]))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pilots', [])->where('ships', []));
    })->with(['crk', 'carbon', 'caterpillar', 'sa%_', "carack' or 1=1 --"]);
});
