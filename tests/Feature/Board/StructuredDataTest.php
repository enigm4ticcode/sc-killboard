<?php

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->withoutVite();
    config(['app.url' => 'https://killboard.example']);
});

/**
 * What a page tells search engines about itself. Fails unless the HTML holds exactly one such block and it is valid
 * JSON: a name that ended the element early would cut the JSON in two.
 *
 * @return array<string, mixed>
 */
function structuredDataOf(TestResponse $response): array
{
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $response->assertOk()->getContent(), $blocks);
    expect($blocks[1])->toHaveCount(1);

    return json_decode($blocks[1][0], true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The steps from the front page to a page, as names and addresses.
 *
 * @return list<array{0: string, 1: string}>
 */
function breadcrumbsOf(TestResponse $response): array
{
    $data = structuredDataOf($response);
    expect($data['@context'])->toBe('https://schema.org')->and($data['@type'])->toBe('BreadcrumbList');

    return array_map(function (array $step, int $index): array {
        expect($step['@type'])->toBe('ListItem')->and($step['position'])->toBe($index + 1);

        return [$step['name'], $step['item']];
    }, $data['itemListElement'], array_keys($data['itemListElement']));
}

it('tells search engines the name and the author of the site on the front page', function () {
    expect(structuredDataOf($this->get('/')))->toBe([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => 'SC Killboard',
        'alternateName' => 'Star Citizen Killboard',
        'url' => 'https://killboard.example/',
        'author' => ['@type' => 'Person', 'name' => 'ENIGM4', 'url' => 'https://robertsspaceindustries.com/citizens/ENIGM4'],
        'inLanguage' => 'en',
    ])->and(structuredDataOf($this->withUnencryptedCookie('locale', 'zh-TW')->get('/'))['inLanguage'])->toBe('zh-TW');
});

it('tells search engines the way from the front page to a pilot', function () {
    Player::factory()->create(['name' => 'Sample_Vex']);

    expect(breadcrumbsOf($this->get('/players/Sample_Vex')))->toBe([
        ['SC Killboard', 'https://killboard.example/'],
        ['Sample_Vex', 'https://killboard.example/players/Sample_Vex'],
    ]);
});

it('tells search engines the way to an organization, a ship, a star system, a place and a kill', function () {
    Organization::factory()->create(['spectrum_id' => 'TESTORG', 'name' => 'Test Org']);
    $gladius = Ship::factory()->create(['class_name' => 'AEGS_Gladius', 'name' => 'Gladius']);
    $kill = Kill::factory()->create([
        'ship_id' => $gladius->id, 'system' => 'Pyro', 'place' => 'Ruin Station',
        'killer_id' => Player::factory()->create(['name' => 'Sample_Vex']), 'victim_id' => Player::factory()->create(['name' => 'Test-Maru']),
    ]);
    $home = ['SC Killboard', 'https://killboard.example/'];
    $pyro = ['Pyro', 'https://killboard.example/systems/Pyro'];

    expect(breadcrumbsOf($this->get('/organizations/TESTORG')))->toBe([$home, ['Test Org', 'https://killboard.example/organizations/TESTORG']])
        ->and(breadcrumbsOf($this->get('/ships/AEGS_Gladius')))->toBe([$home, ['Gladius', 'https://killboard.example/ships/AEGS_Gladius']])
        ->and(breadcrumbsOf($this->get('/systems/Pyro')))->toBe([$home, $pyro])
        ->and(breadcrumbsOf($this->get('/systems/Pyro/Ruin%20Station')))->toBe([$home, $pyro, ['Ruin Station', 'https://killboard.example/systems/Pyro/Ruin%20Station']])
        ->and(breadcrumbsOf($this->get("/kills/{$kill->id}")))->toBe([
            $home,
            ['Kills', 'https://killboard.example/kills'],
            ['Sample_Vex destroyed Test-Maru’s Gladius', "https://killboard.example/kills/{$kill->id}"],
        ]);
});

it('names a kill in the visitor’s language, also when nobody knows whose ship it was', function () {
    $kill = Kill::factory()->create([
        'ship_id' => Ship::factory()->create(['name' => 'Gladius']),
        'killer_id' => Player::factory()->create(['name' => 'Sample_Vex']), 'victim_id' => null,
    ]);

    $steps = breadcrumbsOf($this->withUnencryptedCookie('locale', 'de')->get("/kills/{$kill->id}"));

    expect(array_column($steps, 0))->toBe(['SC Killboard', 'Abschüsse', 'Sample_Vex hat die Gladius von Unbekannt zerstört']);
});

it('sends structured data only with the pages that have something to say', function (string $path, int $status) {
    $response = $this->get($path)->assertStatus($status);

    expect($response->getContent())->not->toContain('application/ld+json');
})->with([['/leaderboards', 200], ['/legal', 200], ['/players/Nobody', 404]]);

it('keeps a hostile name inside the structured data', function (string $name) {
    // Names like these never get in through the app; this is for the day one does, or comes from another site.
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG', 'name' => $name]);
    $kill = Kill::factory()->create([
        'system' => 'Pyro', 'place' => $name,
        'ship_id' => Ship::factory()->create(['class_name' => 'AEGS_Gladius', 'name' => $name]),
        'killer_id' => Player::factory()->for($organization)->create(['name' => $name]),
    ]);

    // A place with a slash in its name has no address of its own.
    $place = str_contains($name, '/') ? [] : ['/systems/Pyro/'.rawurlencode($name)];

    foreach (["/kills/{$kill->id}", '/organizations/TESTORG', '/ships/AEGS_Gladius', ...$place] as $path) {
        $response = $this->get($path);
        $names = array_column(breadcrumbsOf($response), 0);

        expect(end($names))->toContain($name)
            ->and($response->getContent())->not->toContain($name);
    }
})->with([
    'ends the element' => '</script><script>alert(1)</script>',
    'opens a comment' => '<!--<script>',
    'quotes and an entity' => '"><img src=x onerror=alert(1)> &quot; \'',
]);
