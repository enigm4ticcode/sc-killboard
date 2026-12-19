<?php

use App\Enums\KillStanding;
use App\Models\Kill;
use App\Models\Player;
use App\Models\Ship;
use App\Models\User;
use App\Services\Kills\KillIngestor;
use App\Services\Kills\Moderation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| The pages of pilots and places are kept for a short time. Vex shoots and Maru loses the ship, unless a test says
| otherwise. Orrin is a third pilot, and Nyx is what Maru is called after taking a new name in the game: the number
| stays. All of them are made up.
*/

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
});

/**
 * The app of one of the pilots reports that Vex destroyed a ship of Maru's near Daymar, or what the test says instead.
 *
 * @param  string  $body  what the game calls the place: a moon, or "OOC_Stanton" for open space in that star system
 * @param  bool  $atControls  the app adds that its pilot had let go of the controls of that ship only a moment before
 * @param  string  $server  "LIVE", or a test server such as "PTU"
 */
function appTellsOfKill(
    User $user, string $reporter, string $vehicle, string $killer = 'Sample_Vex', string $victim = 'Test-Maru', string $body = 'Stanton_2b_Daymar',
    bool $atControls = false, string $server = 'LIVE',
): Kill {
    $pilots = ['Sample_Vex' => '100000000001', 'Test-Maru' => '100000000002', 'Example_Orrin' => '100000000003', 'Sample_Nyx' => '100000000002'];

    app(KillIngestor::class)->ingest($user, [
        'app_version' => '1.0.0',
        'environment' => $server,
        'pilot' => ['name' => $reporter, 'game_id' => $pilots[$reporter]],
        'kills' => [[
            'key' => hash('sha256', $vehicle),
            'destroyed_at' => now()->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => $vehicle,
            'vehicle_class' => 'RSI_Mantis',
            'owner_id' => $pilots[$victim],
            'killer' => ['name' => $killer, 'game_id' => $pilots[$killer]],
            'reason' => 'Combat',
            'place' => ['source' => 'log', 'body' => $body, 'station' => null, 'station_name' => null, 'at_station' => false, 'jurisdiction' => null],
            ...($atControls ? ['at_controls' => true] : []),
        ]],
    ]);

    return Kill::query()->where('vehicle_id', $vehicle)->sole();
}

/**
 * @return list<string> what the database was asked about kills
 */
function questionsAboutKills(): array
{
    return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'kills'))->values()->all();
}

it('counts for a pilot once and not for every visitor', function () {
    $pilot = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['killer_id' => $pilot->id]);
    expect($this->get('/players/Sample_Vex')->inertiaProps('tally.kills'))->toBe(1);

    // Not reported by an app, so nobody tells the board.
    Kill::factory()->create(['killer_id' => $pilot->id]);
    DB::enableQueryLog();
    $again = $this->get('/players/Sample_Vex')->assertOk();

    expect($again->inertiaProps('tally.kills'))->toBe(1)
        ->and($again->inertiaProps('marks'))->toHaveCount(1)
        ->and($again->inertiaProps('places.0.kills'))->toBe(1)
        ->and(questionsAboutKills())->toBe([]);
});

it('counts for a pilot again after ten minutes, also when nobody told the board', function () {
    $pilot = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['killer_id' => $pilot->id]);
    expect($this->get('/players/Sample_Vex')->inertiaProps('tally.kills'))->toBe(1);

    // Another machine took the kill in, and this one never hears of it.
    Kill::factory()->create(['killer_id' => $pilot->id]);
    $this->travel(601)->seconds();

    expect($this->get('/players/Sample_Vex')->inertiaProps('tally.kills'))->toBe(2);
});

it('keeps the first page of a list for a few seconds', function (string $url) {
    $vex = Player::factory()->create(['name' => 'Sample_Vex']);
    $maru = Player::factory()->create(['name' => 'Test-Maru']);
    $kill = ['killer_id' => $vex->id, 'victim_id' => $maru->id];
    Kill::factory()->create($kill);
    expect($this->get($url)->inertiaProps('feed.data'))->toHaveCount(1);

    Kill::factory()->create([...$kill, 'destroyed_at' => now()]);
    expect($this->get($url)->inertiaProps('feed.data'))->toHaveCount(1);

    // Without anybody telling the board: another machine took the kill in.
    $this->travel(16)->seconds();
    expect($this->get($url)->inertiaProps('feed.data'))->toHaveCount(2);
})->with(['/players/Sample_Vex', '/players/Sample_Vex?show=kills', '/players/Test-Maru?show=losses', '/systems/Stanton', '/systems/Stanton/Daymar']);

it('reads an older page for every visit', function (string $url) {
    config(['killboard.feed.per_page' => 1]);
    $kill = ['killer_id' => Player::factory()->create(['name' => 'Sample_Vex'])->id];
    Kill::factory()->create([...$kill, 'destroyed_at' => now()]);
    $oldest = Kill::factory()->create([...$kill, 'destroyed_at' => now()->subMinutes(10)]);

    $older = $this->get($url)->inertiaProps('feed.older');
    expect($this->get($older)->inertiaProps('feed.data.0.id'))->toBe($oldest->id);

    $between = Kill::factory()->create([...$kill, 'destroyed_at' => now()->subMinutes(5)]);
    expect($this->get($older)->inertiaProps('feed.data.0.id'))->toBe($between->id);
})->with(['/players/Sample_Vex', '/players/Sample_Vex?show=kills', '/systems/Stanton', '/systems/Stanton/Daymar']);

it('shows a reported kill at once on the pages of its killer, its victim, its star system and its place', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');
    appTellsOfKill($maru, 'Test-Maru', '900000000101');

    $pages = ['/players/Sample_Vex', '/players/Sample_Vex?show=kills', '/players/Test-Maru', '/players/Test-Maru?show=losses', '/systems/Stanton', '/systems/Stanton/Daymar'];
    $listed = fn (): array => array_map(fn (string $url): int => count($this->get($url)->inertiaProps('feed.data')), $pages);
    $tally = fn (string $name): array => $this->get("/players/{$name}")->inertiaProps('tally');

    expect($listed())->toBe([1, 1, 1, 1, 1, 1])
        ->and($tally('Sample_Vex'))->toBe(['kills' => 1, 'losses' => 0, 'waiting' => 0])
        ->and($tally('Test-Maru'))->toBe(['kills' => 0, 'losses' => 1, 'waiting' => 0]);

    appTellsOfKill($vex, 'Sample_Vex', '900000000102');

    expect($listed())->toBe([2, 2, 2, 2, 2, 2])
        ->and($tally('Sample_Vex'))->toBe(['kills' => 1, 'losses' => 0, 'waiting' => 1])
        ->and($tally('Test-Maru'))->toBe(['kills' => 0, 'losses' => 1, 'waiting' => 1]);

    // In open space only the star system is known.
    expect(appTellsOfKill($vex, 'Sample_Vex', '900000000103', body: 'OOC_Stanton'))->system->toBe('Stanton')->place->toBeNull()
        ->and($listed())->toBe([3, 3, 3, 3, 3, 2]);
});

it('puts the ships a pilot lost before their app was known on their page at once', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    Player::factory()->create(['name' => 'Test-Maru']);
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');

    expect($this->get('/players/Test-Maru')->inertiaProps('feed.data'))->toBe([])
        ->and($this->get('/players/Test-Maru')->inertiaProps('tally.waiting'))->toBe(0);

    // The first report of Maru's app is about a ship of somebody else. It brings the number the lost ship goes by.
    appTellsOfKill($maru, 'Test-Maru', '900000000102', victim: 'Example_Orrin');

    expect($this->get('/players/Test-Maru')->inertiaProps('feed.data'))->toHaveCount(1)
        ->and($this->get('/players/Test-Maru')->inertiaProps('tally.waiting'))->toBe(1);
});

it('takes the lost ships off the page of the pilot they were listed under when they turn out to be another pilot\'s', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');
    appTellsOfKill($maru, 'Test-Maru', '900000000101');
    $losses = fn (string $name): array => [
        $this->get("/players/{$name}")->inertiaProps('tally.losses'), count($this->get("/players/{$name}?show=losses")->inertiaProps('feed.data')),
    ];

    expect($losses('Test-Maru'))->toBe([1, 1]);

    // The same account and the same number under a new name: the pilot was renamed in the game.
    appTellsOfKill($maru, 'Sample_Nyx', '900000000102', victim: 'Example_Orrin');

    expect($losses('Test-Maru'))->toBe([0, 0])
        ->and($losses('Sample_Nyx'))->toBe([1, 1]);
});

it('moves a kill to the pages of another pilot and place at once when a report that is believed says so', function () {
    [$orrin, $maru] = User::factory()->count(2)->create();
    Player::factory()->for($maru)->verified()->create(['name' => 'Test-Maru']);
    Kill::factory()->create();
    $listed = fn (string $url): int => count($this->get($url)->inertiaProps('feed.data'));

    // Orrin only watched, and says it was Vex, near Daymar.
    appTellsOfKill($orrin, 'Example_Orrin', '900000000101');

    expect($listed('/players/Sample_Vex'))->toBe(1)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'))->toBe(1)
        ->and($listed('/systems/Stanton/Daymar'))->toBe(2);

    // The owner of the ship is verified, so their app is believed: it was Orrin, near Cellin.
    $kill = appTellsOfKill($maru, 'Test-Maru', '900000000101', killer: 'Example_Orrin', body: 'Stanton_2a_Cellin');

    expect($listed('/players/Sample_Vex'))->toBe(0)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'))->toBe(0)
        ->and($listed('/systems/Stanton/Daymar'))->toBe(1)
        ->and($listed('/players/Example_Orrin'))->toBe(1)
        ->and($listed('/systems/Stanton/Cellin'))->toBe(1);

    // Without that report the kill is what Orrin said again.
    app(Moderation::class)->removeReports($kill->reports()->where('user_id', $maru->id)->sole());

    expect($listed('/players/Sample_Vex'))->toBe(1)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'))->toBe(1)
        ->and($listed('/systems/Stanton/Daymar'))->toBe(2)
        ->and($listed('/players/Example_Orrin'))->toBe(0);
});

it('shows at once on the pages of its victim and its place that a ship no longer counts, and that it counts again', function () {
    config(['killboard.counting.most_in_ten_minutes' => 1]);
    [$vex, $maru, $orrin] = User::factory()->count(3)->create();
    $shown = fn (): array => [
        $this->get('/players/Example_Orrin')->inertiaProps('tally.losses'), $this->get('/systems/Stanton/Cellin')->inertiaProps('feed.data.0.standing'),
    ];

    // Vex destroys a ship of Maru's, which Maru's app has not sent yet, and a minute later one of Orrin's near Cellin.
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');
    $this->travel(1)->minutes();
    appTellsOfKill($vex, 'Sample_Vex', '900000000102', victim: 'Example_Orrin', body: 'Stanton_2a_Cellin');
    appTellsOfKill($orrin, 'Example_Orrin', '900000000102', victim: 'Example_Orrin', body: 'Stanton_2a_Cellin');

    expect($shown())->toBe([1, 'counted']);

    // With the earlier ship confirmed, Orrin's is one more than a pilot may destroy within ten minutes here.
    $earlier = appTellsOfKill($maru, 'Test-Maru', '900000000101');

    expect($shown())->toBe([0, 'too_many']);

    app(Moderation::class)->removeReports($earlier->reports()->where('user_id', $maru->id)->sole());

    expect($shown())->toBe([1, 'counted']);
});

it('takes a ship off the pages at once when the app of the pilot credited with it says they had just been at its controls', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    $kill = appTellsOfKill($vex, 'Sample_Vex', '900000000101', victim: 'Example_Orrin');
    // The app of the owner is first: until the other app speaks, this ship is a kill like any other.
    $boarded = appTellsOfKill($maru, 'Test-Maru', '900000000102');

    $pages = ['/', '/players/Sample_Vex', '/players/Sample_Vex?show=kills', '/players/Test-Maru', '/players/Test-Maru?show=losses', '/systems/Stanton', '/systems/Stanton/Daymar'];
    $listed = fn (): array => array_map(fn (string $url): int => count($this->get($url)->inertiaProps('feed.data')), $pages);
    $waiting = fn (string $name): int => $this->get("/players/{$name}")->inertiaProps('tally.waiting');

    expect($listed())->toBe([2, 2, 2, 1, 1, 2, 2])
        ->and([$waiting('Sample_Vex'), $waiting('Test-Maru')])->toBe([2, 1])
        ->and($this->get('/live')->json('latestId'))->toBe($boarded->id);
    $this->get("/kills/{$boarded->id}")->assertOk();

    appTellsOfKill($vex, 'Sample_Vex', '900000000102', atControls: true);

    expect($listed())->toBe([1, 1, 1, 0, 0, 1, 1])
        ->and([$waiting('Sample_Vex'), $waiting('Test-Maru')])->toBe([1, 0])
        ->and($this->get('/live')->json('latestId'))->toBe($kill->id);
    $this->get("/kills/{$boarded->id}")->assertNotFound();
});

it('shows at once that the next kill counts again when the one before it turns out to be no kill', function () {
    config(['killboard.counting.most_in_ten_minutes' => 1]);
    [$vex, $maru, $orrin] = User::factory()->count(3)->create();
    $shown = fn (): array => [
        $this->get('/players/Sample_Vex')->inertiaProps('tally.kills'), $this->get('/players/Test-Maru')->inertiaProps('tally.losses'),
        $this->get('/players/Example_Orrin')->inertiaProps('tally.losses'), $this->get('/systems/Stanton/Cellin')->inertiaProps('feed.data.0.standing'),
    ];

    // Vex blows up a ship of Maru's from its own controls, which an app that knows nothing of that reports as a kill,
    // and a minute later destroys a ship of Orrin's near Cellin: one more than a pilot may destroy within ten minutes here.
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');
    appTellsOfKill($maru, 'Test-Maru', '900000000101');
    $this->travel(1)->minutes();
    appTellsOfKill($vex, 'Sample_Vex', '900000000102', victim: 'Example_Orrin', body: 'Stanton_2a_Cellin');
    appTellsOfKill($orrin, 'Example_Orrin', '900000000102', victim: 'Example_Orrin', body: 'Stanton_2a_Cellin');

    expect($shown())->toBe([1, 1, 0, 'too_many']);

    // The app of Vex has learned of it and reads the log again.
    appTellsOfKill($vex, 'Sample_Vex', '900000000101', atControls: true);

    expect($shown())->toBe([1, 0, 1, 'counted']);
});

it('takes a ship off the pages at once when the app that reported it as a kill says afterwards that its pilot had been at the controls', function () {
    $vex = User::factory()->create();
    $boarded = appTellsOfKill($vex, 'Sample_Vex', '900000000101');

    $pages = ['/', '/players/Sample_Vex', '/players/Sample_Vex?show=kills'];
    $listed = fn (): array => array_map(fn (string $url): int => count($this->get($url)->inertiaProps('feed.data')), $pages);

    expect($listed())->toBe([1, 1, 1])
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'))->toBe(1);

    // Nobody else reported it, and no other kill changes with it: the board still has to hear of it.
    appTellsOfKill($vex, 'Sample_Vex', '900000000101', atControls: true);

    expect($listed())->toBe([0, 0, 0])
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'))->toBe(0);
    $this->get("/kills/{$boarded->id}")->assertNotFound();
});

it('takes such a ship out of the places and the numbers of the front page at once', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    $shown = fn (): array => [$this->get('/')->inertiaProps('places'), $this->get('/')->inertiaProps('activity.kills')];

    // The only ship that was destroyed near Daymar.
    appTellsOfKill($maru, 'Test-Maru', '900000000101');

    expect($shown())->toBe([[['system' => 'Stanton', 'place' => 'Daymar', 'url' => '/systems/Stanton/Daymar', 'kills' => 1]], 1]);

    appTellsOfKill($vex, 'Sample_Vex', '900000000101', atControls: true);

    // Its place has no page any more, so the front page must not go on linking to it.
    $this->get('/systems/Stanton/Daymar')->assertNotFound();
    expect($shown())->toBe([[], 0]);
});

it('takes such a ship out of the numbers and the places of its star system and its place at once', function () {
    [$vex, $maru, $orrin] = User::factory()->count(3)->create();
    $shown = fn (): array => [
        $this->get('/systems/Stanton')->inertiaProps('tally'),
        array_column($this->get('/systems/Stanton')->inertiaProps('places'), 'kills', 'url'),
        $this->get('/systems/Stanton/Cellin')->inertiaProps('tally.all'),
    ];

    // Two ships near Cellin, one of them reported by a bystander, and the only ship near Daymar.
    appTellsOfKill($orrin, 'Example_Orrin', '900000000101', body: 'Stanton_2a_Cellin');
    appTellsOfKill($maru, 'Test-Maru', '900000000102', body: 'Stanton_2a_Cellin');
    appTellsOfKill($maru, 'Test-Maru', '900000000103');

    expect($shown())->toBe([['day' => 3, 'week' => 3, 'all' => 3], ['/systems/Stanton/Cellin' => 2, '/systems/Stanton/Daymar' => 1], 2]);

    // The app of the pilot at the controls knows the place better than the bystander's did: the ship has to leave the
    // place it was listed at.
    expect(appTellsOfKill($vex, 'Sample_Vex', '900000000101', atControls: true))->standing->toBe(KillStanding::AtControls)->place->toBe('Daymar');
    appTellsOfKill($vex, 'Sample_Vex', '900000000103', atControls: true);

    // Daymar has no page any more, so the page of the star system must not go on linking to it.
    $this->get('/systems/Stanton/Daymar')->assertNotFound();
    expect($shown())->toBe([['day' => 1, 'week' => 1, 'all' => 1], ['/systems/Stanton/Cellin' => 1], 1]);
});

it('takes such a ship out of the rankings at once when it had counted', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    Ship::factory()->create(['class_name' => 'RSI_Mantis']);
    $ranked = fn (string $url, string $pilots): array => [
        array_column($this->get($url)->inertiaProps('biggest'), 'url'), array_column($this->get($url)->inertiaProps($pilots), 'kills'),
    ];
    $shown = fn (): array => [...$ranked('/', 'top'), ...$ranked('/leaderboards?period=month', 'pilots'), ...$ranked('/leaderboards?period=all', 'pilots')];

    // An app that knows nothing of the controls yet and the app of the owner: a kill, and it counts.
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');
    $boarded = appTellsOfKill($maru, 'Test-Maru', '900000000101');

    expect($shown())->toBe([["/kills/{$boarded->id}"], [1], ["/kills/{$boarded->id}"], [1], ["/kills/{$boarded->id}"], [1]]);

    appTellsOfKill($vex, 'Sample_Vex', '900000000101', atControls: true);

    // Its page is gone, so the biggest ships of the week must not go on linking to it.
    $this->get("/kills/{$boarded->id}")->assertNotFound();
    expect($shown())->toBe([[], [], [], [], [], []]);
});

it('leaves the rankings alone when such a ship was in none of them', function (string $server, array $reportedBy, KillStanding $standing) {
    $apps = ['Sample_Vex' => User::factory()->create(), 'Test-Maru' => User::factory()->create()];
    $tells = fn (string $pilot, bool $atControls = false): Kill => appTellsOfKill($apps[$pilot], $pilot, '900000000101', atControls: $atControls, server: $server);
    $ranked = fn (): array => [$this->get('/')->inertiaProps('top'), $this->get('/leaderboards?period=month')->inertiaProps('pilots')];

    expect(collect($reportedBy)->map(fn (string $pilot): Kill => $tells($pilot))->last()->standing)->toBe($standing)
        ->and($ranked())->toBe([[], []]);

    // Not reported by an app, so nobody tells the board: the rankings show it when they are built again, and not before.
    Kill::factory()->create();

    expect($tells('Sample_Vex', atControls: true)->standing)->toBe(KillStanding::AtControls)
        ->and($ranked())->toBe([[], []]);
})->with([
    'only one app had reported it' => ['LIVE', ['Test-Maru'], KillStanding::Unconfirmed],
    'it counted on a test server' => ['PTU', ['Sample_Vex', 'Test-Maru'], KillStanding::Counted],
]);

it('leaves the rankings alone when a kill that counts stays on the board', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    expect($this->get('/')->inertiaProps('top'))->toBe([]);

    // Every confirmed kill would build them again otherwise, and they are the expensive part.
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');

    expect(appTellsOfKill($maru, 'Test-Maru', '900000000101')->standing)->toBe(KillStanding::Counted)
        ->and($this->get('/')->inertiaProps('top'))->toBe([])
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally.kills'))->toBe(1);
});

it('builds no page again for a ship that is not on the board and never was', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    // An ordinary kill, so that the board knows both pilots and the front page has something to keep.
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');
    appTellsOfKill($maru, 'Test-Maru', '900000000101');
    $this->get('/')->assertOk();
    DB::enableQueryLog();
    $askedByTheNextVisit = function (): array {
        DB::flushQueryLog();
        $this->get('/')->assertOk();

        return questionsAboutKills();
    };

    // No app has reported this ship before. It was on no page and is on none now, and one account can send any number
    // of these.
    expect(appTellsOfKill($vex, 'Sample_Vex', '900000000102', atControls: true)->standing)->toBe(KillStanding::AtControls)
        ->and($askedByTheNextVisit())->toBe([]);

    // What the app of the owner adds leaves it where it is.
    expect(appTellsOfKill($maru, 'Test-Maru', '900000000102'))->standing->toBe(KillStanding::AtControls)->reports_count->toBe(2)
        ->and($askedByTheNextVisit())->toBe([]);

    // Unlike a kill.
    appTellsOfKill($vex, 'Sample_Vex', '900000000103');
    expect($askedByTheNextVisit())->not->toBe([]);
});

it('keeps such a ship off the pages when the report of its owner is removed', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    appTellsOfKill($vex, 'Sample_Vex', '900000000101');
    $boarded = appTellsOfKill($maru, 'Test-Maru', '900000000101');
    appTellsOfKill($vex, 'Sample_Vex', '900000000101', atControls: true);

    // Without the report of the owner, a kill would be unconfirmed and listed.
    app(Moderation::class)->removeReports($boarded->reports()->where('user_id', $maru->id)->sole());

    expect($this->get('/players/Sample_Vex')->inertiaProps('feed.data'))->toBe([])
        ->and($this->get('/players/Sample_Vex')->inertiaProps('tally'))->toBe(['kills' => 0, 'losses' => 0, 'waiting' => 0]);
    $this->get("/kills/{$boarded->id}")->assertNotFound();
});

it('puts a ship back on the pages at once when the report that kept it off the board is removed', function () {
    [$vex, $maru] = User::factory()->count(2)->create();
    $boarded = appTellsOfKill($maru, 'Test-Maru', '900000000101');
    appTellsOfKill($vex, 'Sample_Vex', '900000000101', atControls: true);

    $shown = fn (): array => [
        count($this->get('/players/Test-Maru')->inertiaProps('feed.data')), $this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'),
        $this->get("/kills/{$boarded->id}")->status(),
    ];

    expect($shown())->toBe([0, 0, 404]);

    // What is left is the report of the owner, which knows of no controls: a kill like any other that one app reported.
    app(Moderation::class)->removeReports($boarded->reports()->where('user_id', $vex->id)->sole());

    expect($shown())->toBe([1, 1, 200]);
});

it('takes the kills of removed reports off the pages at once', function () {
    $forged = appTellsOfKill(User::factory()->create(), 'Sample_Vex', '900000000101');
    Kill::factory()->create();

    expect($this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'))->toBe(1)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('feed.data'))->toHaveCount(1)
        ->and($this->get('/systems/Stanton/Daymar')->inertiaProps('feed.data'))->toHaveCount(2);

    app(Moderation::class)->removeReports($forged->reports()->sole());

    expect($this->get('/players/Sample_Vex')->inertiaProps('tally.waiting'))->toBe(0)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('feed.data'))->toBe([])
        ->and($this->get('/systems/Stanton/Daymar')->inertiaProps('feed.data'))->toHaveCount(1);
});

it('takes the name of a removed pilot off their page at once', function () {
    $pilot = Player::factory()->create(['name' => 'Sample_Vex']);
    Kill::factory()->create(['killer_id' => $pilot->id]);
    expect($this->get('/players/Sample_Vex')->inertiaProps('feed.data.0.killer.name'))->toBe('Sample_Vex');

    app(Moderation::class)->anonymize($pilot);

    expect($this->get("/players/Removed_Pilot_{$pilot->id}")->inertiaProps('feed.data.0.killer.name'))->toBe("Removed_Pilot_{$pilot->id}");
});

it('takes the lost ships of a released pilot off their page at once', function () {
    $pilot = Player::factory()->create(['name' => 'Test-Maru']);
    Kill::factory()->create(['victim_id' => $pilot->id]);

    expect($this->get('/players/Test-Maru')->inertiaProps('tally.losses'))->toBe(1)
        ->and($this->get('/players/Test-Maru?show=losses')->inertiaProps('feed.data'))->toHaveCount(1);

    app(Moderation::class)->release($pilot);

    expect($this->get('/players/Test-Maru')->inertiaProps('tally.losses'))->toBe(0)
        ->and($this->get('/players/Test-Maru?show=losses')->inertiaProps('feed.data'))->toBe([]);
});
