<?php

use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Enums\ShipKind;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Models\User;
use App\Services\Board;
use App\Support\ClientIp;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;

beforeEach(fn () => $this->withoutVite());

function kills(int $count, array $attributes = []): void
{
    foreach (range(1, $count) as $number) {
        Kill::factory()->create([
            'destroyed_at' => now()->subMinutes($number),
            'ship_id' => Ship::factory()->for(Ship::factory(), 'baseShip'),
            'killer_ship_id' => Ship::factory()->for(Ship::factory(), 'baseShip'),
            'killer_id' => Player::factory()->for(Organization::factory()),
            'victim_id' => Player::factory()->for(Organization::factory()),
            ...$attributes,
        ]);
    }
}

/**
 * @return array{total: int, confirmed: int}
 */
function score(int $total, int $confirmed): array
{
    return ['total' => $total, 'confirmed' => $confirmed];
}

it('shows the home page without any kills', function () {
    $this->get('/')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Home', false)
        ->where('latest', null)
        ->where('feed', ['data' => [], 'older' => null, 'newest' => null])
        ->where('top', ['unconfirmed' => [], 'confirmed' => []])
        ->where('organizations', ['unconfirmed' => [], 'confirmed' => []])
        ->where('places', [])
        ->where('biggest', [])
        ->where('activity', ['kills' => 0, 'confirmed' => 0, 'pilots' => 0, 'organizations' => 0, 'ships' => 0, 'places' => 0])
        ->whereType('boardVersion', 'string')
        ->where('fleet', [])
        ->where('servers', 'unknown')
        ->where('release', ['version' => null, 'url' => null]));
});

it('shows real ships with a picture of their own while the board is empty, the longest first', function () {
    $pictured = Ship::factory()->count(9)->sequence(fn (Sequence $sequence): array => [
        'length' => 20 + $sequence->index, 'image_hash' => str_repeat((string) $sequence->index, 64),
    ])->create();
    Ship::factory()->create(['name' => 'Unpictured']);
    Ship::factory()->for($pictured->first(), 'baseShip')->create(['name' => 'Variant', 'image_hash' => str_repeat('e', 64)]);
    Ship::factory()->create(['name' => 'Buggy', 'kind' => ShipKind::Ground, 'image_hash' => str_repeat('f', 64)]);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('fleet', 7)
        ->where('fleet', fn (Collection $fleet): bool => $fleet->pluck('name')->diff($pictured->pluck('name'))->isEmpty()
            && $fleet->pluck('length')->all() === $fleet->pluck('length')->sortDesc()->values()->all()
            && $fleet->every(fn (array $ship): bool => $ship['image'] !== null)));
});

it('shows no ships to look at once the board has a kill', function () {
    Ship::factory()->count(3)->create(['image_hash' => str_repeat('a', 64)]);
    kills(1);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('fleet', []));
});

it('sends a kill in the agreed shape and nothing private', function () {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG', 'name' => 'Test Org']);
    $killer = Player::factory()->verified()->for($organization)->for(User::factory())->create(['name' => 'Sample_Vex']);
    $victim = Player::factory()->create(['name' => 'Test-Maru']);
    $base = Ship::factory()->create(['name' => 'Asgard', 'image_hash' => str_repeat('a', 64)]);
    $ship = Ship::factory()->for($base, 'baseShip')->create(['name' => 'Asgard War', 'length' => 30, 'beam' => 20.5]);
    $kill = Kill::factory()->create([
        'destroyed_at' => '2026-12-11 09:08:07.065', 'ship_id' => $ship->id, 'killer_ship_id' => null,
        'killer_id' => $killer->id, 'victim_id' => $victim->id, 'victim_game_id' => '100000000002', 'environment' => 'PTU',
    ]);

    $response = $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('latest', [
            'id' => $kill->id,
            'url' => "/kills/{$kill->id}",
            'destroyedAt' => '2026-12-11T09:08:07.065Z',
            'ship' => [
                'id' => $ship->id, 'name' => 'Asgard War', 'url' => "/ships/{$ship->class_name}", 'manufacturer' => 'Test Shipyards', 'kind' => 'ship', 'length' => 30, 'beam' => 20.5,
                'image' => [
                    'small' => '/ship-images/'.str_repeat('a', 64).'-small.webp',
                    'large' => '/ship-images/'.str_repeat('a', 64).'-large.webp',
                ],
            ],
            'killer' => [
                'name' => 'Sample_Vex', 'url' => '/players/Sample_Vex', 'avatar' => null, 'verified' => true,
                'organization' => ['name' => 'Test Org', 'sid' => 'TESTORG', 'url' => '/organizations/TESTORG', 'icon' => null],
            ],
            'killerShip' => null,
            'victim' => ['name' => 'Test-Maru', 'url' => '/players/Test-Maru', 'avatar' => null, 'verified' => false, 'organization' => null],
            'reason' => 'Combat',
            'system' => 'Stanton',
            'systemUrl' => '/systems/Stanton',
            'place' => 'Daymar',
            'placeUrl' => '/systems/Stanton/Daymar',
            'testServer' => 'PTU',
            'reports' => 2,
            'standing' => 'counted',
            'confirmed' => true,
        ]));

    expect($response->getContent())->not->toContain('100000000002')
        ->not->toContain($kill->vehicle_id)
        ->not->toContain($killer->user->discord_id);
});

it('says of a kill whether it is confirmed and whether it is suspicious, and never why', function (array $stored, string $standing, bool $confirmed) {
    $kill = Kill::factory()->create($stored);

    $page = $this->get("/kills/{$kill->id}")->assertOk();

    expect($page->inertiaProps('kill.standing'))->toBe($standing)
        ->and($page->inertiaProps('kill.confirmed'))->toBe($confirmed)
        ->and($this->get('/')->inertiaProps('latest.standing'))->toBe($standing)
        ->and(json_encode(Arr::except($page->inertiaProps(), 'messages')))->not->toContain('too_many')->not->toContain('same_victim')->not->toContain('limits');
})->with([
    'both apps reported it' => [['standing' => KillStanding::Counted], 'counted', true],
    'one side alone' => [['standing' => KillStanding::Unconfirmed], 'unconfirmed', false],
    'confirmed and over a limit' => [['standing' => KillStanding::TooMany], 'suspicious', true],
    'confirmed and over another' => [['standing' => KillStanding::SameVictim], 'suspicious', true],
    'unconfirmed and over a limit' => [['standing' => KillStanding::Unconfirmed, 'suspicion' => KillStanding::SameVictim], 'suspicious', false],
    // The release that runs until the end of a deploy confirms a kill without touching the column it does not know.
    'confirmed by the release before this one' => [['standing' => KillStanding::Counted, 'suspicion' => KillStanding::TooMany], 'counted', true],
]);

it('labels test servers but not the live and hotfix servers', function (string $environment, ?string $label) {
    Kill::factory()->create(['environment' => $environment]);

    expect(app(Board::class)->latest()['testServer'])->toBe($label);
})->with([['LIVE', null], ['HOTFIX', null], ['PTU', 'PTU'], ['EPTU', 'EPTU'], ['TECH-PREVIEW', 'TECH-PREVIEW']]);

it('runs the same number of queries however many kills there are', function (string $url) {
    $count = function () use ($url): int {
        Cache::store('array')->flush();
        // As the server does between two requests.
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();

        return count(DB::getQueryLog());
    };

    kills(2);
    $few = $count();
    kills(20);

    expect($count())->toBe($few)->and($few)->toBeLessThan(65);
})->with(['/', '/kills', '/leaderboards', '/kills?system=Stanton', '/systems/Stanton', '/systems/Stanton/Daymar']);

it('does not ask the database again for a cached home page', function () {
    kills(3);
    $this->get('/')->assertOk();

    DB::enableQueryLog();
    $this->get('/')->assertOk();

    expect(DB::getQueryLog())->toBe([]);
});

it('pages through every kill exactly once, newest first', function (string $start) {
    config(['killboard.feed.per_page' => 3]);
    $time = now()->startOfSecond();
    // Several kills in the same second and even in the same millisecond.
    foreach ([900, 900, 500, 120, 120, 120, 54, 0] as $milliseconds) {
        Kill::factory()->create(['destroyed_at' => $time->copy()->addMilliseconds($milliseconds)]);
    }
    $expected = Kill::query()->orderByDesc('destroyed_at')->orderByDesc('id')->pluck('id')->all();

    $seen = [];
    $url = $start;
    while ($url !== null) {
        $feed = $this->get($url)->assertOk()->inertiaProps('feed');
        $seen = [...$seen, ...array_column($feed['data'], 'id')];
        expect($feed['older'] ?? $start)->toStartWith($start)
            // An older page leads back to the first one, which stays what it was: the same list.
            ->and($feed['newest'])->toBe($url === $start ? null : $start);
        $url = $feed['older'];
    }

    expect($seen)->toBe($expected);
})->with(['/', '/kills', '/kills?system=Stanton', '/systems/Stanton', '/systems/Stanton/Daymar']);

it('knows the newest page, which stays up to date, from an older one', function () {
    config(['killboard.feed.per_page' => 1]);
    kills(2);

    $newest = $this->get('/kills');
    expect($newest->inertiaProps('newest'))->toBeTrue()
        ->and($this->get($newest->inertiaProps('feed.older'))->inertiaProps('newest'))->toBeFalse();
});

it('treats a damaged cursor as the first page', function (string $query) {
    $kill = Kill::factory()->create();

    $response = $this->get("/kills?{$query}")->assertOk();
    expect($response->inertiaProps('feed.data.0.id'))->toBe($kill->id)->and($response->inertiaProps('newest'))->toBeTrue();
})->with(['cursor=abc', 'cursor=', 'cursor[]=1', 'cursor=99999999999999999999-1', 'cursor=%00', 'cursor=%FF%FE']);

it('filters kills by system and ship', function () {
    $gladius = Ship::factory()->create(['name' => 'Gladius']);
    $inPyro = Kill::factory()->create(['system' => 'Pyro', 'ship_id' => $gladius->id]);
    Kill::factory()->create(['system' => 'Pyro']);
    Kill::factory()->create(['system' => 'Stanton', 'ship_id' => $gladius->id]);

    $this->get('/kills?system=Pyro&ship=gladius')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Kills', false)
        ->has('feed.data', 1)
        ->where('feed.data.0.id', $inPyro->id)
        ->where('systems', ['Pyro', 'Stanton'])
        ->where('filters', ['system' => 'Pyro', 'ship' => 'gladius']));

    $this->get('/kills?ship=Nothing')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('feed.data', 0));
});

it('offers only star systems that exist as a filter', function () {
    foreach (['Stanton', 'Free Gold', 'Pyro'] as $system) {
        Kill::factory()->create(['system' => $system]);
    }

    $this->get('/kills')->assertInertia(fn (AssertableInertia $page) => $page->where('systems', ['Pyro', 'Stanton']));
});

it('keeps the filters in the link to older kills', function () {
    config(['killboard.feed.per_page' => 1]);
    Kill::factory()->count(2)->create(['system' => 'Nyx']);

    expect($this->get('/kills?system=Nyx')->inertiaProps('feed.older'))->toStartWith('/kills?system=Nyx&cursor=');
});

it('shows one kill with others of the same pilot from around that time', function () {
    $killer = Player::factory()->create();
    $time = now()->subDays(2);
    $kill = Kill::factory()->create(['killer_id' => $killer->id, 'destroyed_at' => $time]);
    $near = Kill::factory()->create(['killer_id' => $killer->id, 'destroyed_at' => $time->copy()->subHours(11)]);
    Kill::factory()->create(['killer_id' => $killer->id, 'destroyed_at' => $time->copy()->subHours(13)]);
    Kill::factory()->create(['destroyed_at' => $time]);

    $this->get("/kills/{$kill->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('KillShow', false)
        ->where('kill.id', $kill->id)
        ->where('kill.standing', 'counted')
        ->missing('limits')
        ->has('alsoToday', 1)
        ->where('alsoToday.0.id', $near->id));
});

it('answers 404 for kills that do not exist', function (string $id) {
    $this->get("/kills/{$id}")->assertNotFound();
})->with(['1', '0', '99999999999999999999999999']);

it('shows a pilot', function () {
    $user = User::factory()->create();
    $pilot = Player::factory()->for($user)->create(['name' => 'Sample_Vex']);
    $gladius = Ship::factory()->create(['name' => 'Gladius']);
    $arrow = Ship::factory()->create(['name' => 'Arrow']);
    Kill::factory()->count(2)->create(['killer_id' => $pilot->id, 'ship_id' => $gladius->id, 'killer_ship_id' => $arrow->id, 'place' => 'Yela']);
    Kill::factory()->create(['killer_id' => $pilot->id]);
    Kill::factory()->testServer()->create(['killer_id' => $pilot->id]);
    Kill::factory()->create(['victim_id' => $pilot->id]);
    $latestLoss = Kill::factory()->create(['victim_id' => $pilot->id, 'destroyed_at' => now()]);
    // Only one of the two apps has sent these.
    Kill::factory()->unconfirmed()->create(['killer_id' => $pilot->id, 'place' => 'Yela', 'destroyed_at' => now()->subDays(6)]);
    Kill::factory()->unconfirmed()->create(['victim_id' => $pilot->id, 'destroyed_at' => now()->subDays(6)]);

    $this->get('/players/Sample_Vex')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('PlayerShow', false)
        ->where('pilot.name', 'Sample_Vex')
        ->where('tally', ['kills' => score(4, 3), 'losses' => score(3, 2)])
        ->has('marks', 3)
        ->where('marks.0.ship.name', 'Gladius')
        ->where('marks.0.count', 2)
        ->where('flown', fn ($flown) => count($flown) === 1 && $flown[0]['ship']['name'] === 'Arrow' && $flown[0]['count'] === 2)
        ->where('places', [
            ['system' => 'Stanton', 'place' => 'Yela', 'url' => '/systems/Stanton/Yela', 'kills' => 3],
            ['system' => 'Stanton', 'place' => 'Daymar', 'url' => '/systems/Stanton/Daymar', 'kills' => 1],
        ])
        ->where('show', 'all')
        ->has('feed.data', 8)
        ->where('feed.data.0.id', $latestLoss->id)
        ->where('isViewer', false));

    expect($this->get('/players/Sample_Vex?show=kills')->inertiaProps('feed.data'))->toHaveCount(5);

    $this->actingAs($user)->get('/players/Sample_Vex?show=losses')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('show', 'losses')
        ->has('feed.data', 3)
        ->where('feed.data.0.id', $latestLoss->id)
        ->where('isViewer', true));
});

it('keeps the tab in the link to older losses', function () {
    config(['killboard.feed.per_page' => 1]);
    $pilot = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->count(2)->create(['victim_id' => $pilot->id]);

    expect($this->get('/players/Sample_Vex?show=losses')->inertiaProps('feed.older'))
        ->toStartWith('/players/Sample_Vex?show=losses&cursor=');
});

it('sends other spellings of a pilot name to the right one', function () {
    Player::factory()->create(['name' => 'Sample_Vex']);

    $this->get('/players/sample_vex?show=losses')->assertRedirect('/players/Sample_Vex?show=losses');
    $this->get('/players/Nobody')->assertNotFound();
    $this->get('/players/Sample%00Vex')->assertNotFound();
    $this->get('/players/'.str_repeat('a', 300))->assertNotFound();
});

it('shows an organization with the kills of its members', function () {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    $member = Player::factory()->for($organization)->create();
    $quiet = Player::factory()->for($organization)->create();
    Kill::factory()->count(2)->create(['killer_id' => $member->id]);
    Kill::factory()->create(['victim_id' => $quiet->id]);
    Kill::factory()->create();

    $this->get('/organizations/TESTORG')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('OrganizationShow', false)
        ->where('organization.sid', 'TESTORG')
        ->where('tally', ['kills' => score(2, 2), 'losses' => score(1, 1)])
        ->has('pilots', 1)
        ->where('pilots.0.pilot.name', $member->name)
        ->where('pilots.0.kills', 2)
        ->where('pilots.0.confirmed', 2)
        ->has('marks', 2)
        ->where('places.0.kills', 2)
        ->where('show', 'all')
        ->has('feed.data', 3));

    expect($this->get('/organizations/TESTORG?show=kills')->inertiaProps('feed.data'))->toHaveCount(2)
        ->and($this->get('/organizations/TESTORG?show=losses')->inertiaProps('feed.data'))->toHaveCount(1);

    $this->get('/organizations/testorg')->assertRedirect('/organizations/TESTORG');
    $this->get('/organizations/NOPE')->assertNotFound();
    $this->get('/organizations/%00')->assertNotFound();
});

it('pages through the kills and losses of an organization, each once', function () {
    config(['killboard.feed.per_page' => 2]);
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    [$one, $other] = Player::factory()->count(2)->for($organization)->create();
    $expected = [];

    foreach ([['killer_id' => $one->id], ['victim_id' => $other->id], ['killer_id' => $one->id, 'victim_id' => $other->id], ['victim_id' => $one->id], ['killer_id' => $other->id]] as $minutes => $pilots) {
        $expected[] = Kill::factory()->create(['destroyed_at' => now()->subMinutes($minutes), ...$pilots])->id;
        Kill::factory()->create(['destroyed_at' => now()->subMinutes($minutes)]);
    }

    $seen = [];

    for ($url = '/organizations/TESTORG'; $url !== null; $url = $feed['older']) {
        $feed = $this->get($url)->inertiaProps('feed');
        array_push($seen, ...array_column($feed['data'], 'id'));
    }

    expect($seen)->toBe($expected);
});

it('counts for an organization once a minute and not for every visitor', function () {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    Kill::factory()->create(['killer_id' => Player::factory()->for($organization)]);
    $this->get('/organizations/TESTORG');

    DB::enableQueryLog();
    $this->get('/organizations/TESTORG')->assertOk();

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'count(')))->toBeEmpty();
});

it('limits how often somebody can ask for pages that are not cached', function (string $url, bool $limited) {
    RateLimiter::increment(md5('pages'.ClientIp::rateLimitKey(Request::create('/'))), amount: 240);

    $this->get($url)->assertStatus($limited ? 429 : 200);
})->with([['/', false], ['/kills', false], ['/kills?cursor=', false], ['/?cursor=1-1', true], ['/kills?cursor=1-1', true], ['/kills?ship=Gladius', true], ['/kills?system=Pyro', true]]);

it('shows how far somebody got with the app', function () {
    $this->get('/app')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('AppPage', false)->where('progress', null));

    $user = User::factory()->create();
    $this->actingAs($user)->get('/app')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('progress', ['connected' => false, 'firstKillUrl' => null]));

    $user->createToken('Test PC', ['report-kills']);
    $reports = fn (Kill $kill, ReporterRole $role) => KillReport::query()->create(['kill_id' => $kill->id, 'user_id' => $user->id, 'role' => $role, 'key' => hash('sha256', (string) $kill->id), 'payload' => []]);
    // A ship they lost, and one they saw somebody else destroy: no kills of theirs.
    $reports(Kill::factory()->create(), ReporterRole::Victim);
    $reports(Kill::factory()->create(), ReporterRole::Witness);

    $this->actingAs($user)->get('/app')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('progress', ['connected' => true, 'firstKillUrl' => null]));

    [$older, $newer] = Kill::factory()->count(2)->create();
    $reports($older, ReporterRole::Killer);
    $reports($newer, ReporterRole::Killer);

    $this->actingAs($user)->get('/app')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('progress', ['connected' => true, 'firstKillUrl' => "/kills/{$newer->id}"]));
});

it('shows a ship its credited pilot blew up from its own controls nowhere', function () {
    config(['killboard.feed.per_page' => 1]);
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    $vex = Player::factory()->for($organization)->create(['name' => 'Sample_Vex']);
    $maru = Player::factory()->for($organization)->create(['name' => 'Test-Maru']);
    $reclaimer = Ship::factory()->create(['class_name' => 'AEGS_Reclaimer', 'name' => 'Reclaimer']);
    $user = User::factory()->create();

    // Two kills of Vex near Daymar. Between them and after them, a ship of Maru's that Vex boarded and blew up in Pyro.
    $newer = Kill::factory()->create(['killer_id' => $vex->id, 'destroyed_at' => now()->subMinutes(30)]);
    $older = Kill::factory()->create(['killer_id' => $vex->id, 'destroyed_at' => now()->subMinutes(90)]);
    [$boarded] = Kill::factory()->atControls()->count(2)
        ->sequence(['destroyed_at' => now()->subMinutes(60)], ['destroyed_at' => now()->subMinutes(5)])
        ->create(['killer_id' => $vex->id, 'victim_id' => $maru->id, 'ship_id' => $reclaimer->id, 'killer_ship_id' => $reclaimer->id, 'system' => 'Pyro', 'place' => 'Bloom']);
    KillReport::query()->create(['kill_id' => $boarded->id, 'user_id' => $user->id, 'role' => ReporterRole::Killer, 'key' => hash('sha256', 'boarded'), 'payload' => []]);

    // Every page of a list, the newest kills first.
    $listed = function (string $url): array {
        $ids = [];

        for (; $url !== null; $url = $feed['older']) {
            $feed = $this->get($url)->assertOk()->inertiaProps('feed');
            array_push($ids, ...array_column($feed['data'], 'id'));
        }

        return $ids;
    };
    $daymar = [['system' => 'Stanton', 'place' => 'Daymar', 'url' => '/systems/Stanton/Daymar', 'kills' => 2]];

    $this->get("/kills/{$boarded->id}")->assertNotFound();
    $this->get('/systems/Pyro')->assertNotFound();
    $this->get('/systems/Pyro/Bloom')->assertNotFound();
    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('latest.id', $newer->id)
        ->where('places', $daymar)
        ->where('activity', ['kills' => 2, 'confirmed' => 2, 'pilots' => 1, 'organizations' => 1, 'ships' => 2, 'places' => 1])
        ->etc());
    $this->get('/kills')->assertInertia(fn (AssertableInertia $page) => $page->where('systems', ['Stanton'])->etc());
    // The organization of both pilots has the two kills of Vex and lost no ship: the two Maru lost are no kills.
    $this->get('/leaderboards?kills=confirmed')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('places', $daymar)->where('pilots.0.kills', 2)->where('organizations.0.kills', 2)->where('organizationLosses', [])->etc());
    $this->get("/kills/{$newer->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('alsoToday', fn (Collection $kills): bool => $kills->pluck('id')->all() === [$older->id])->etc());

    expect($this->get('/search?q=bloom')->inertiaProps('places'))->toBe([])
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally'))->toBe(['kills' => score(2, 2), 'losses' => score(0, 0)])
        ->and($this->get('/players/Test-Maru')->inertiaProps('tally'))->toBe(['kills' => score(0, 0), 'losses' => score(0, 0)])
        ->and($this->get('/organizations/TESTORG')->inertiaProps('tally'))->toBe(['kills' => score(2, 2), 'losses' => score(0, 0)])
        ->and($this->get('/ships/AEGS_Reclaimer')->inertiaProps('tally'))->toBe(['kills' => score(0, 0), 'losses' => score(0, 0)]);

    foreach (['/', '/kills', '/players/Sample_Vex', '/players/Sample_Vex?show=kills', '/organizations/TESTORG', '/organizations/TESTORG?show=kills'] as $url) {
        expect($listed($url))->toBe([$newer->id, $older->id]);
    }

    foreach ([
        '/kills?system=Pyro', '/kills?ship=reclaimer', '/players/Test-Maru', '/players/Test-Maru?show=losses', '/organizations/TESTORG?show=losses',
        '/ships/AEGS_Reclaimer', '/ships/AEGS_Reclaimer?show=kills', '/ships/AEGS_Reclaimer?show=losses',
    ] as $url) {
        expect($listed($url))->toBe([]);
    }

    // The app of the pilot reported it, and there is no page to send them to.
    $this->actingAs($user)->get('/app')->assertInertia(fn (AssertableInertia $page) => $page->where('progress.firstKillUrl', null)->etc());
});

it('explains how kills count, with every text the page asks for', function () {
    $this->get('/how-kills-count')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('HowKillsCount', false));

    preg_match_all("/\['(\w+)', (\d+)\]/", File::get(resource_path('js/pages/HowKillsCount.vue')), $chapters, PREG_SET_ORDER);
    $shown = collect($chapters)->flatMap(fn (array $chapter): array => [
        "how.{$chapter[1]}",
        ...array_map(fn (int $number): string => "how.{$chapter[1]}_{$number}", range(1, (int) $chapter[2])),
    ]);

    expect([...$shown, 'how.title', 'how.intro', 'how.promise_1', 'how.promise_2', 'how.promise_3'])
        ->toEqualCanonicalizing(array_values(array_filter(array_keys(require lang_path('en/site.php')), fn (string $key): bool => str_starts_with($key, 'how.'))));
});

it('shows the legal page', function () {
    $this->get('/legal')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('Legal', false)->missing('pageMessages'));
});

it('shows the terms of use in the language of the visitor', function (string $locale, string $title) {
    $this->withHeader('Accept-Language', $locale)->get('/terms')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Terms', false)
        ->where('pageMessages', fn (Collection $texts): bool => $texts['terms.title'] === $title && $texts->has('terms.liability_1')));
})->with([['en', 'Terms of use'], ['de', 'Nutzungsbedingungen'], ['zh-TW', '使用條款']]);

it('shows a ship with what it destroyed and how often it was lost', function () {
    $gladius = Ship::factory()->create(['class_name' => 'AEGS_Gladius', 'name' => 'Gladius']);
    $hunter = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->count(2)->create(['ship_id' => $gladius->id, 'killer_id' => $hunter->id, 'place' => 'Yela']);
    Kill::factory()->create(['killer_ship_id' => $gladius->id]);
    Kill::factory()->testServer()->create(['ship_id' => $gladius->id]);
    Kill::factory()->create();

    $this->get('/ships/AEGS_Gladius')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('ShipShow', false)
        ->where('ship.name', 'Gladius')
        ->where('tally', ['kills' => score(1, 1), 'losses' => score(2, 2)])
        ->has('pilots', 1)
        ->where('pilots.0.pilot.name', 'Sample_Vex')
        ->where('places', [['system' => 'Stanton', 'place' => 'Yela', 'url' => '/systems/Stanton/Yela', 'kills' => 2]])
        ->where('show', 'all')
        ->has('feed.data', 4));

    expect($this->get('/ships/AEGS_Gladius?show=kills')->inertiaProps('feed.data'))->toHaveCount(1)
        ->and($this->get('/ships/AEGS_Gladius?show=losses')->inertiaProps('feed.data'))->toHaveCount(3);
});

it('shows class names that go by one name on one page', function () {
    $carrack = Ship::factory()->create(['class_name' => 'ANVL_Carrack', 'name' => 'Carrack']);
    $paint = Ship::factory()->create(['class_name' => 'ANVL_Carrack_BIS2950', 'name' => 'Carrack', 'listed_as_id' => $carrack->id]);
    $hunter = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['ship_id' => $carrack->id, 'killer_id' => $hunter->id, 'place' => 'Yela']);
    $ofPaint = Kill::factory()->create(['ship_id' => $paint->id, 'killer_id' => $hunter->id, 'place' => 'Yela']);
    Kill::factory()->create(['killer_ship_id' => $paint->id]);
    Kill::factory()->create();

    $this->get('/ships/ANVL_Carrack_BIS2950?show=losses')->assertRedirect('/ships/ANVL_Carrack?show=losses');
    $this->get('/ships/anvl_carrack_bis2950')->assertRedirect('/ships/ANVL_Carrack');

    $this->get('/ships/ANVL_Carrack')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('ship.url', '/ships/ANVL_Carrack')
        ->where('tally', ['kills' => score(1, 1), 'losses' => score(2, 2)])
        ->where('pilots.0.kills', 2)
        ->where('places.0.kills', 2)
        ->has('feed.data', 3));

    expect($this->get('/ships/ANVL_Carrack?show=kills')->inertiaProps('feed.data'))->toHaveCount(1)
        ->and($this->get('/ships/ANVL_Carrack?show=losses')->inertiaProps('feed.data'))->toHaveCount(2)
        ->and($this->get("/kills/{$ofPaint->id}")->inertiaProps('kill.ship.url'))->toBe('/ships/ANVL_Carrack');
});

it('counts class names that go by one name as one ship in every list', function () {
    $carrack = Ship::factory()->create(['class_name' => 'ANVL_Carrack', 'name' => 'Carrack', 'length' => 126]);
    $paint = Ship::factory()->create(['class_name' => 'ANVL_Carrack_BIS2950', 'name' => 'Carrack', 'length' => 126, 'listed_as_id' => $carrack->id]);
    $gladius = Ship::factory()->create(['class_name' => 'AEGS_Gladius', 'name' => 'Gladius', 'length' => 20]);
    $hunter = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['ship_id' => $paint->id, 'killer_id' => $hunter->id, 'killer_ship_id' => $gladius->id, 'destroyed_at' => now()->subHours(4)]);
    Kill::factory()->create(['ship_id' => $carrack->id, 'killer_id' => $hunter->id, 'killer_ship_id' => $paint->id, 'destroyed_at' => now()->subHours(3)]);
    $newest = Kill::factory()->create(['ship_id' => $paint->id, 'killer_id' => $hunter->id, 'killer_ship_id' => $carrack->id, 'destroyed_at' => now()->subHours(2)]);
    Kill::factory()->count(2)->create(['ship_id' => $gladius->id, 'killer_id' => $hunter->id, 'killer_ship_id' => null, 'destroyed_at' => now()->subHours(5)]);

    $carracks = ['/ships/ANVL_Carrack', 3];
    $counts = fn (array $ships): array => array_map(fn (array $row): array => [$row['ship']['url'], $row['count']], $ships);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('ships', fn (Collection $ships): bool => $counts($ships->all()) === [$carracks, ['/ships/AEGS_Gladius', 2]])
        ->where('top.confirmed.0.marks', fn (Collection $marks): bool => $counts($marks->all()) === [$carracks, ['/ships/AEGS_Gladius', 2]])
        ->where('biggest', fn (Collection $kills): bool => $kills->pluck('id')->all() === [$newest->id, Kill::query()->where('ship_id', $gladius->id)->max('id')])
        ->where('activity.ships', 2));

    expect($counts($this->get('/players/Sample_Vex')->inertiaProps('flown')))->toBe([['/ships/ANVL_Carrack', 2], ['/ships/AEGS_Gladius', 1]]);
});

it('finds a ship in any spelling and no other', function () {
    Ship::factory()->create(['class_name' => 'AEGS_Gladius']);

    $this->get('/ships/aegs_gladius?show=losses')->assertRedirect('/ships/AEGS_Gladius?show=losses');
    $this->get('/ships/AEGS')->assertNotFound();
    $this->get('/ships/AEGS%25')->assertNotFound();
    $this->get('/ships/%00')->assertNotFound();
});

it('keeps the list in the links to older and to the newest kills', function (string $url) {
    config(['killboard.feed.per_page' => 1]);
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG']);
    $pilot = Player::factory()->for($organization)->create(['name' => 'Sample_Vex']);
    $ship = Ship::factory()->create(['class_name' => 'AEGS_Gladius']);
    Kill::factory()->count(2)->create(['killer_id' => $pilot->id, 'killer_ship_id' => $ship->id]);

    $older = $this->get("{$url}?show=kills")->inertiaProps('feed.older');

    expect($older)->toStartWith("{$url}?show=kills&cursor=")
        // And in the link back to the newest ones.
        ->and($this->get($older)->inertiaProps('feed.newest'))->toBe("{$url}?show=kills")
        ->and($this->get("{$url}?show=kills")->inertiaProps('feed.newest'))->toBeNull()
        ->and($this->get($url)->inertiaProps('feed.older'))->toStartWith("{$url}?cursor=");
})->with(['/players/Sample_Vex', '/organizations/TESTORG', '/ships/AEGS_Gladius']);

it('shows a star system and a place in it, however new they are', function () {
    $at = fn (string $system, string $place, array $attributes = []) => Kill::factory()->create(['system' => $system, 'place' => $place, 'destroyed_at' => now()->subHours(2), ...$attributes]);
    $at('Castra', 'Cascade & Sons Outpost #9');
    $at('Castra', 'Cascade & Sons Outpost #9', ['destroyed_at' => now()->subDays(3)]);
    $at('Castra', 'Stanton Gateway', ['destroyed_at' => now()->subDays(20)]);
    $at('Pyro', 'Stanton Gateway');

    $this->get('/systems/Castra')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('PlaceShow', false)
        ->where('system', ['name' => 'Castra', 'url' => '/systems/Castra'])
        ->where('place', null)
        ->where('tally', ['day' => score(1, 1), 'week' => score(2, 2), 'all' => score(3, 3)])
        ->has('places', 2)
        ->where('places.0.kills', 2)
        ->has('pilots', 3)
        ->has('ships', 3)
        ->has('feed.data', 3));

    $this->get($this->get('/')->inertiaProps('latest.placeUrl'))->assertOk();
    $this->get($this->get('/systems/Castra')->inertiaProps('places.0.url'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('place.name', 'Cascade & Sons Outpost #9')
        ->where('places', [])
        ->where('tally', ['day' => score(1, 1), 'week' => score(2, 2), 'all' => score(2, 2)])
        ->has('feed.data', 2));

    expect($this->get('/systems/Pyro/Stanton%20Gateway')->inertiaProps('feed.data'))->toHaveCount(1);
});

it('sends other spellings of a star system and a place to the right one', function (string $path, ?string $right) {
    Kill::factory()->unconfirmed()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);

    $answer = $this->get($path);

    $right === null ? $answer->assertNotFound() : $answer->assertRedirect($right);
})->with([
    ['/systems/pyro', '/systems/Pyro'],
    ['/systems/PYRO?cursor=5-5', '/systems/Pyro?cursor=5-5'],
    ['/systems/pyro/ruin%20station', '/systems/Pyro/Ruin%20Station'],
    ['/systems/Pyro/RUIN%20STATION', '/systems/Pyro/Ruin%20Station'],
    ['/systems/pyr', null],
    ['/systems/stanton/ruin%20station', null],
]);

it('sends nobody in a circle to a place whose last kill has just left the board', function () {
    $kill = Kill::factory()->unconfirmed()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);
    // From now on both names are in lists that are kept for a while.
    $this->get('/search?q=pyro')->assertOk();
    $kill->update(['standing' => KillStanding::AtControls]);

    $this->get('/systems/Pyro')->assertNotFound();
    $this->get('/systems/Pyro/Ruin%20Station')->assertNotFound();
});

it('answers 404 for places without kills', function (string $path) {
    Kill::factory()->create(['system' => 'Pyro', 'place' => 'Ruin Station']);

    $this->get($path)->assertNotFound();
})->with(['/systems/Nowhere', '/systems/Pyro/Nowhere', '/systems/Stanton/Ruin%20Station', '/systems/Pyro/%00']);
