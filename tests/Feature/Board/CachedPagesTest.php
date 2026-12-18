<?php

use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use App\Services\Kills\KillIngestor;
use App\Services\Kills\Moderation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| The pages of pilots and places are kept for a short time. Vex shoots and Maru loses the ship; both are made up.
*/

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
});

/**
 * The app of Vex or of Maru reports that Vex destroyed a ship of Maru's near Daymar.
 */
function appTellsOfKill(User $user, string $reporter, string $vehicle): Kill
{
    $pilots = ['Sample_Vex' => '100000000001', 'Test-Maru' => '100000000002'];

    app(KillIngestor::class)->ingest($user, [
        'app_version' => '1.0.0',
        'environment' => 'LIVE',
        'pilot' => ['name' => $reporter, 'game_id' => $pilots[$reporter]],
        'kills' => [[
            'key' => hash('sha256', $vehicle),
            'destroyed_at' => now()->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => $vehicle,
            'vehicle_class' => 'RSI_Mantis',
            'owner_id' => $pilots['Test-Maru'],
            'killer' => ['name' => 'Sample_Vex', 'game_id' => $pilots['Sample_Vex']],
            'reason' => 'Combat',
            'place' => ['source' => 'log', 'body' => 'Stanton_2b_Daymar', 'station' => null, 'station_name' => null, 'at_station' => false, 'jurisdiction' => null],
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
