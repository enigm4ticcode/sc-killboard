<?php

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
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

it('shows at most eight', function () {
    Player::factory()->count(10)->create();

    expect(foundPilots('pilot_'))->toHaveCount(8);
});

it('finds ships and places', function () {
    Ship::factory()->create(['name' => 'Gladius', 'class_name' => 'AEGS_Gladius']);
    Ship::factory()->create(['name' => 'Arrow']);
    Kill::factory()->count(2)->create(['system' => 'Pyro', 'place' => 'Gladstone Outpost']);
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);

    $this->get('/search?q=GLAD')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('ships', 1)
        ->where('ships.0.url', '/ships/AEGS_Gladius')
        ->where('places', [['system' => 'Pyro', 'place' => 'Gladstone Outpost', 'url' => '/systems/Pyro/Gladstone%20Outpost', 'kills' => 2]]));
    expect($this->get('/search?q=pyro')->inertiaProps('places'))->toHaveCount(2);
});
