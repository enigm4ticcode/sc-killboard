<?php

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Services\Kills\Moderation;
use App\Services\Sitemap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->withoutVite();
    config(['app.url' => 'https://killboard.example']);
});

/**
 * The addresses an index or a file lists, as a reader of XML gets them. Fails when the answer is not well-formed.
 *
 * @return list<string>
 */
function addressesIn(TestResponse $response): array
{
    $response->assertOk()->assertHeader('Content-Type', 'application/xml');

    $document = new DOMDocument;
    expect($document->loadXML($response->getContent()))->toBeTrue();

    return array_map(fn (DOMElement $address): string => $address->textContent, iterator_to_array($document->getElementsByTagName('loc'), false));
}

/**
 * @return list<string>
 */
function pathsIn(TestResponse $response): array
{
    return array_map(fn (string $address): string => Str::after($address, 'https://killboard.example'), addressesIn($response));
}

it('names a file for every kind of page, at the site’s own address', function () {
    Kill::factory()->create();
    Organization::factory()->create();

    $response = $this->get('https://another.example/sitemap.xml');

    expect(addressesIn($response))->toBe([
        'https://killboard.example/sitemap-pages-1.xml',
        'https://killboard.example/sitemap-ships-1.xml',
        'https://killboard.example/sitemap-places-1.xml',
        'https://killboard.example/sitemap-organizations-1.xml',
        'https://killboard.example/sitemap-pilots-1.xml',
    ])
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=3600')
        ->and($response->headers->getCookies())->toBe([]);
});

it('names no file for a kind of page that does not exist yet', function () {
    expect(pathsIn($this->get('/sitemap.xml')))->toBe(['/sitemap-pages-1.xml']);

    $this->get('/sitemap-pilots-1.xml')->assertNotFound()->assertContent('');
});

it('lists the pages that are always there', function () {
    expect(pathsIn($this->get('/sitemap-pages-1.xml')))->toBe(['/', '/kills', '/leaderboards', '/leaderboards?kills=confirmed', '/app', '/how-kills-count', '/legal', '/terms']);
});

it('lists every ship that has a page of its own', function () {
    $carrack = Ship::factory()->create(['class_name' => 'ANVL_Carrack']);
    Ship::factory()->create(['class_name' => 'ANVL_Carrack_BIS2950', 'listed_as_id' => $carrack->id]);
    Ship::factory()->create(['class_name' => 'AEGS_Gladius']);

    expect(pathsIn($this->get('/sitemap-ships-1.xml')))->toBe(['/ships/ANVL_Carrack', '/ships/AEGS_Gladius']);
});

it('lists every star system and every place a kill was reported from', function () {
    Kill::factory()->count(2)->create(['system' => 'Pyro', 'place' => 'Ruin Station']);
    Kill::factory()->create(['system' => 'Pyro', 'place' => null]);
    Kill::factory()->create(['system' => 'Castra', 'place' => 'Cascade & Sons Outpost #9']);
    Kill::factory()->create(['system' => null, 'place' => 'Nowhere']);

    $response = $this->get('/sitemap-places-1.xml');

    expect(pathsIn($response))->toBe([
        '/systems/Castra', '/systems/Castra/Cascade%20&%20Sons%20Outpost%20%239', '/systems/Pyro', '/systems/Pyro/Ruin%20Station',
    ])->and($response->getContent())->toContain('Cascade%20&amp;%20Sons');

    foreach (pathsIn($response) as $path) {
        $this->get($path)->assertOk();
    }
});

it('leaves out a star system and a place that are known from a test server only', function () {
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);
    Kill::factory()->testServer()->create(['system' => 'Pyro', 'place' => 'Test Only Moon']);
    Kill::factory()->testServer()->create(['system' => 'Castra', 'place' => null]);

    expect(pathsIn($this->get('/sitemap-places-1.xml')))->toBe(['/systems/Pyro', '/systems/Pyro/Ruin%20Station']);
});

it('leaves out a star system and a place that are known only from ships their credited pilot blew up from their own controls', function () {
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);
    Kill::factory()->atControls()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);
    Kill::factory()->atControls()->create(['system' => 'Pyro', 'place' => 'Bloom']);
    Kill::factory()->atControls()->create(['system' => 'Castra', 'place' => null]);

    expect(pathsIn($this->get('/sitemap-places-1.xml')))->toBe(['/systems/Pyro', '/systems/Pyro/Ruin%20Station']);

    // Such a ship is on the board nowhere, so these two have no page a search engine could be sent to.
    $this->get('/systems/Pyro/Bloom')->assertNotFound();
    $this->get('/systems/Castra')->assertNotFound();
});

it('lists every organization', function () {
    Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    Organization::factory()->create(['spectrum_id' => 'SAMPLE-2']);

    expect(pathsIn($this->get('/sitemap-organizations-1.xml')))->toBe(['/organizations/TESTORG', '/organizations/SAMPLE-2']);
});

it('lists every pilot except those who were taken off the board', function () {
    Player::factory()->create(['name' => 'Sample_Vex']);
    $removed = Player::factory()->create(['name' => 'Test-Maru']);
    Player::factory()->create(['name' => 'Sample-Orin']);
    app(Moderation::class)->anonymize($removed);

    $response = $this->get('/sitemap-pilots-1.xml');

    expect(pathsIn($response))->toBe(['/players/Sample_Vex', '/players/Sample-Orin'])
        ->and($response->getContent())->not->toContain('Removed_Pilot');
});

it('takes a pilot out of the lists at once when they are taken off the board, not when the hour is over', function () {
    config(['killboard.sitemap.addresses_per_file' => 2]);
    Player::factory()->create(['name' => 'Sample_Vex']);
    $removed = Player::factory()->create(['name' => 'Test-Maru']);
    Player::factory()->create(['name' => 'Sample-Orin']);

    expect(pathsIn($this->get('/sitemap.xml')))->toContain('/sitemap-pilots-2.xml')
        ->and(pathsIn($this->get('/sitemap-pilots-1.xml')))->toBe(['/players/Sample_Vex', '/players/Test-Maru'])
        ->and(pathsIn($this->get('/sitemap-pilots-2.xml')))->toBe(['/players/Sample-Orin']);

    app(Moderation::class)->anonymize($removed);

    expect(pathsIn($this->get('/sitemap.xml')))->toContain('/sitemap-pilots-1.xml')->not->toContain('/sitemap-pilots-2.xml')
        ->and(pathsIn($this->get('/sitemap-pilots-1.xml')))->toBe(['/players/Sample_Vex', '/players/Sample-Orin']);

    $this->get('/sitemap-pilots-2.xml')->assertNotFound();
});

it('splits a long list into numbered files, always in the same order', function () {
    config(['killboard.sitemap.addresses_per_file' => 2]);
    foreach (['Sample_One', 'Sample_Two', 'Sample_Three', 'Sample_Four', 'Sample_Five'] as $name) {
        Player::factory()->create(['name' => $name]);
    }

    expect(pathsIn($this->get('/sitemap.xml')))->toBe([
        '/sitemap-pages-1.xml', '/sitemap-pages-2.xml', '/sitemap-pages-3.xml', '/sitemap-pages-4.xml',
        '/sitemap-pilots-1.xml', '/sitemap-pilots-2.xml', '/sitemap-pilots-3.xml',
    ])
        ->and(pathsIn($this->get('/sitemap-pilots-1.xml')))->toBe(['/players/Sample_One', '/players/Sample_Two'])
        ->and(pathsIn($this->get('/sitemap-pilots-2.xml')))->toBe(['/players/Sample_Three', '/players/Sample_Four'])
        ->and(pathsIn($this->get('/sitemap-pilots-3.xml')))->toBe(['/players/Sample_Five']);

    $this->get('/sitemap-pilots-4.xml')->assertNotFound()->assertContent('');
});

it('answers 404 for a file there cannot be', function (string $path) {
    $this->get($path)->assertNotFound();
})->with(['/sitemap-pilots-0.xml', '/sitemap-kills-1.xml', '/sitemap-pilots.xml', '/sitemap-pilots-1234567.xml']);

it('keeps a list for an hour and does not ask the database in between', function () {
    Player::factory()->create(['name' => 'Sample_Vex']);
    $this->get('/sitemap.xml')->assertOk();
    $this->get('/sitemap-pilots-1.xml')->assertOk();

    Player::factory()->create(['name' => 'Test-Maru']);
    DB::enableQueryLog();

    expect(pathsIn($this->get('/sitemap-pilots-1.xml')))->toBe(['/players/Sample_Vex'])
        ->and(pathsIn($this->get('/sitemap.xml')))->toBe(['/sitemap-pages-1.xml', '/sitemap-pilots-1.xml'])
        ->and(DB::getQueryLog())->toBe([]);

    $this->travel(61)->minutes();

    expect(pathsIn($this->get('/sitemap-pilots-1.xml')))->toBe(['/players/Sample_Vex', '/players/Test-Maru']);
});

it('is named in robots.txt and lists nothing that robots.txt keeps search engines away from', function () {
    config(['app.url' => 'https://sc-killboard.com']);
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);
    Organization::factory()->create();
    $robots = file_get_contents(public_path('robots.txt'));

    expect($robots)->toContain("\nSitemap: https://sc-killboard.com".route('sitemap', absolute: false)."\n");

    preg_match_all('/^Disallow: (\S+)$/m', $robots, $rules);
    $forbidden = array_map(fn (string $rule): string => '#^'.str_replace('\*', '.*', preg_quote($rule, '#')).'#', $rules[1]);
    $listed = [];

    foreach (Sitemap::KINDS as $kind) {
        array_push($listed, ...addressesIn($this->get("/sitemap-{$kind}-1.xml")));
    }

    expect($forbidden)->not->toBeEmpty()->and(count($listed))->toBeGreaterThan(8);

    foreach ($listed as $address) {
        $path = Str::after($address, 'https://sc-killboard.com');

        // A single kill has no place in the lists either: the pages of pilots, ships and places lead to it.
        expect($path)->not->toMatch('#^/kills/#');

        foreach ($forbidden as $rule) {
            expect($path)->not->toMatch($rule);
        }
    }
});
