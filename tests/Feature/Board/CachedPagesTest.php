<?php

use App\Models\Kill;
use App\Models\Player;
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
 */
function appTellsOfKill(
    User $user, string $reporter, string $vehicle, string $killer = 'Sample_Vex', string $victim = 'Test-Maru', string $body = 'Stanton_2b_Daymar',
): Kill {
    $pilots = ['Sample_Vex' => '100000000001', 'Test-Maru' => '100000000002', 'Example_Orrin' => '100000000003', 'Sample_Nyx' => '100000000002'];

    app(KillIngestor::class)->ingest($user, [
        'app_version' => '1.0.0',
        'environment' => 'LIVE',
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
