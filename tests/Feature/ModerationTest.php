<?php

use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Jobs\DiscardPicture;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\Player;
use App\Models\PlayerGameId;
use App\Models\Ship;
use App\Models\User;
use App\Services\Kills\KillIngestor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| A forger makes up kills; Vex and Maru are real.
*/
beforeEach(function (): void {
    Queue::fake();
    $this->forger = User::factory()->create(['name' => 'Forger']);
    $this->vex = User::factory()->create();
    $this->maru = User::factory()->create();
});

/**
 * @param  array{string, string}  $pilot  name and game number
 * @param  array{string, string}  $killer
 */
function tell(User $user, array $pilot, string $vehicle, array $killer, string $owner, string $ship = 'RSI_Mantis'): Kill
{
    app(KillIngestor::class)->ingest($user, [
        'app_version' => '1.0.0',
        'environment' => 'LIVE',
        'pilot' => ['name' => $pilot[0], 'game_id' => $pilot[1]],
        'kills' => [[
            'key' => hash('sha256', $vehicle),
            'destroyed_at' => now()->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => $vehicle,
            'vehicle_class' => $ship,
            'owner_id' => $owner,
            'killer' => ['name' => $killer[0], 'game_id' => $killer[1]],
            'reason' => 'Combat',
        ]],
    ]);

    return Kill::query()->where('vehicle_id', $vehicle)->sole();
}

it('removes everything a forger reported and keeps what others saw', function (bool $deleted): void {
    $forged = tell($this->forger, ['Forger_One', '666'], '1', ['Forger_One', '666'], '777', 'RSI_MadeUp');
    tell($this->forger, ['Forger_One', '666'], '2', ['Nobody_Real', '888'], '666');
    // A real kill, but the forger told it first and named somebody else.
    $real = tell($this->forger, ['Forger_One', '666'], '3', ['Nobody_Real', '888'], '102', 'RSI_MadeUp');
    tell($this->vex, ['Sample_Vex', '101'], '3', ['Sample_Vex', '101'], '102');
    $other = tell($this->maru, ['Test-Maru', '102'], '4', ['Test-Maru', '102'], '888');

    expect($real->fresh()->killer->name)->toBe('Nobody_Real')
        ->and($other->fresh()->victim->name)->toBe('Nobody_Real');

    if ($deleted) {
        $this->actingAs($this->forger)->delete('/account')->assertRedirect();
    }

    $this->artisan('reports:remove', ['kill' => $forged->id, '--ban' => true, '--force' => true])
        ->expectsOutputToContain('3 reports removed; 2 kills are gone')
        ->expectsOutputToContain($deleted ? 'nobody to ban' : 'The account is banned')
        ->assertSuccessful();

    expect(Kill::query()->orderBy('vehicle_id')->pluck('vehicle_id')->all())->toBe(['3', '4'])
        ->and($real->fresh())->killer->name->toBe('Sample_Vex')->ship->class_name->toBe('RSI_Mantis')->reports_count->toBe(1)
        ->and($other->fresh()->victim_id)->toBeNull()
        ->and(Player::query()->where('name', 'Nobody_Real')->exists())->toBeFalse()
        ->and(Ship::query()->where('class_name', 'RSI_MadeUp')->exists())->toBeFalse()
        ->and(KillReport::query()->count())->toBe(2)
        ->and(PlayerGameId::query()->orderBy('game_id')->pluck('game_id')->all())->not->toContain('888');
})->with(['while the account exists' => [false], 'after it was deleted' => [true]]);

it('deletes the site\'s own copy of the picture of a pilot that only a forger named', function (): void {
    setUpPictureBucket();
    $forged = tell($this->forger, ['Forger_One', '666'], '1', ['Nobody_Real', '888'], '777');
    tell($this->vex, ['Sample_Vex', '101'], '2', ['Sample_Vex', '101'], '102');
    Player::findByName('Nobody_Real')->update(['picture_hash' => SAMPLE_COPY]);
    Player::findByName('Sample_Vex')->update(['picture_hash' => str_repeat('b', 32)]);

    $this->artisan('reports:remove', ['kill' => $forged->id, '--force' => true])->assertSuccessful();

    expect(Player::query()->where('name', 'Nobody_Real')->exists())->toBeFalse();
    Queue::assertPushed(DiscardPicture::class, 1);
    Queue::assertPushed(DiscardPicture::class, fn (DiscardPicture $job): bool => $job->kind === 'pilots' && $job->hash === SAMPLE_COPY);
});

it('no longer counts a kill when the reports of one of its two sides are removed', function (): void {
    tell($this->vex, ['Sample_Vex', '101'], '5', ['Sample_Vex', '101'], '666');
    $kill = tell($this->forger, ['Forger_One', '666'], '5', ['Sample_Vex', '101'], '666');

    expect($kill->standing)->toBe(KillStanding::Counted);

    $this->artisan('reports:remove', ['kill' => $kill->id, '--report' => $kill->reports()->where('user_id', $this->forger->id)->sole()->id, '--force' => true])
        ->assertSuccessful();

    expect($kill->fresh())->reports_count->toBe(1)->standing->toBe(KillStanding::Unconfirmed);
});

it('asks which report is meant when several accounts saw the kill', function (): void {
    $kill = tell($this->forger, ['Forger_One', '666'], '1', ['Forger_One', '666'], '102');
    tell($this->maru, ['Test-Maru', '102'], '1', ['Forger_One', '666'], '102');

    $this->artisan('reports:remove', ['kill' => $kill->id, '--force' => true])->expectsOutputToContain('Several accounts')->assertFailed();
    expect(KillReport::query()->count())->toBe(2);

    $report = $kill->reports()->where('role', ReporterRole::Killer)->sole();
    $this->artisan('reports:remove', ['kill' => $kill->id, '--report' => $report->id, '--force' => true])->assertSuccessful();
    expect(KillReport::query()->sole()->user_id)->toBe($this->maru->id);
});

it('removes nothing without a yes', function (): void {
    $kill = tell($this->vex, ['Sample_Vex', '101'], '1', ['Sample_Vex', '101'], '102');

    $this->artisan('reports:remove', ['kill' => $kill->id])
        ->expectsConfirmation("Remove 1 reports of {$this->vex->name} (account {$this->vex->id})? This cannot be undone.", 'no')
        ->assertFailed();
    $this->artisan('reports:remove', ['kill' => 999999])->assertFailed();

    expect(KillReport::query()->count())->toBe(1);
});

it('shuts a banned account out everywhere', function (): void {
    $kill = tell($this->forger, ['Forger_One', '666'], '1', ['Forger_One', '666'], '102');
    $token = $this->forger->createToken('Test-PC', ['report-kills'])->plainTextToken;
    DB::table('sessions')->insert(['id' => 'x', 'user_id' => $this->forger->id, 'payload' => '', 'last_activity' => 0]);

    $this->artisan('reports:remove', ['kill' => $kill->id, '--ban' => true, '--force' => true])->assertSuccessful();

    $this->withToken($token)->getJson('/api/app/v1/session')->assertUnauthorized();
    expect($this->forger->fresh()->banned_at)->not->toBeNull()
        ->and(DB::table('sessions')->count())->toBe(0)
        ->and($this->forger->players()->count())->toBe(0);
});

it('gives a pilot back to whoever reports next', function (): void {
    $kill = tell($this->forger, ['Sample_Vex', '102'], '1', ['Sample_Vex', '102'], '555');
    $named = tell($this->maru, ['Test-Maru', '103'], '2', ['Test-Maru', '103'], '102');
    expect($named->victim->name)->toBe('Sample_Vex');

    $this->artisan('pilots:release', ['name' => 'sample_vex'])->assertSuccessful();

    expect($named->fresh()->victim_id)->toBeNull()
        ->and($kill->fresh()->killer->name)->toBe('Sample_Vex');

    tell($this->vex, ['Sample_Vex', '101'], '3', ['Sample_Vex', '101'], '103');
    expect(Player::findByName('Sample_Vex')->user_id)->toBe($this->vex->id);
    $this->artisan('pilots:release', ['name' => 'Who_Is_This'])->assertFailed();
});

it('takes a pilot off the board who asks for it, and keeps them off', function (): void {
    $kill = tell($this->vex, ['Sample_Vex', '101'], '1', ['Test-Maru', '102'], '101');
    $player = Player::findByName('Test-Maru');
    $player->update(['avatar' => 'https://robertsspaceindustries.com/x.png']);

    $this->artisan('pilots:remove', ['name' => 'test-maru', '--force' => true])->assertSuccessful();

    $again = tell($this->vex, ['Sample_Vex', '101'], '2', ['Test-Maru', '102'], '101');

    expect($again->killer->name)->toBe("Removed_Pilot_{$player->id}")
        ->and($kill->fresh()->killer)->avatar->toBeNull()->name->toBe("Removed_Pilot_{$player->id}")
        ->and(json_encode(DB::table('players')->get()).json_encode(DB::table('kill_reports')->get()))->not->toContain('Maru');

    $this->withoutVite()->get('/players/Test-Maru')->assertNotFound();
    $this->artisan('pilots:remove', ['name' => 'Test-Maru', '--force' => true])->assertFailed();
});

it('takes a false name off every ship, also under numbers the pilot no longer has', function (): void {
    // Two ships of pilots who do not use the app; the name of the first was already right.
    tell($this->vex, ['Sample_Vex', '101'], '1', ['Example_Orrin', '201'], '101');
    $first = tell($this->vex, ['Sample_Vex', '101'], '2', ['Sample_Vex', '101'], '201');
    $second = tell($this->vex, ['Sample_Vex', '101'], '3', ['Sample_Vex', '101'], '202');
    expect($first->fresh()->victim->name)->toBe('Example_Orrin');

    // The forger claims one number after the other with reports the site ignores.
    foreach (['201', '202'] as $number) {
        app(KillIngestor::class)->ingest($this->forger, [
            'app_version' => '1.0.0', 'environment' => 'LIVE', 'pilot' => ['name' => 'Insulting_Name', 'game_id' => $number],
            'kills' => [[
                'key' => hash('sha256', $number), 'destroyed_at' => now()->format('Y-m-d\TH:i:s.v\Z'), 'vehicle_id' => '9', 'vehicle_class' => 'RSI_Mantis',
                'owner_id' => '1', 'killer' => ['name' => 'Insulting_Name', 'game_id' => '0'], 'reason' => 'Combat',
            ]],
        ]);
    }
    expect($first->fresh()->victim->name)->toBe('Insulting_Name')->and($second->fresh()->victim->name)->toBe('Insulting_Name');

    $this->artisan('pilots:release', ['name' => 'Insulting_Name'])->assertSuccessful();
    expect($first->fresh()->victim_id)->toBeNull()->and($second->fresh()->victim_id)->toBeNull();

    tell($this->vex, ['Sample_Vex', '101'], '4', ['Example_Orrin', '201'], '101');
    expect($first->fresh()->victim->name)->toBe('Example_Orrin');
});

it('keeps a name an honest report supplied when a forger named the same pilot later', function (): void {
    tell($this->vex, ['Sample_Vex', '101'], '1', ['Example_Orrin', '201'], '101');
    $honest = tell($this->vex, ['Sample_Vex', '101'], '2', ['Sample_Vex', '101'], '201');
    $this->travel(5)->minutes();
    $forged = tell($this->forger, ['Forger_One', '666'], '3', ['Example_Orrin', '888'], '777');

    $this->artisan('reports:remove', ['kill' => $forged->id, '--force' => true])->assertSuccessful();

    expect($honest->fresh()->victim->name)->toBe('Example_Orrin')
        ->and(PlayerGameId::query()->where('game_id', '888')->exists())->toBeFalse();
});

it('leaves the names of removed pilots to them', function (): void {
    $this->artisan('pilots:remove', ['name' => Player::factory()->create()->name, '--force' => true])->assertSuccessful();
    $removed = Player::query()->sole();
    $token = $this->forger->createToken('Test-PC', ['report-kills'])->plainTextToken;
    $kill = [
        'key' => hash('sha256', '1'), 'destroyed_at' => now()->format('Y-m-d\TH:i:s.v\Z'), 'vehicle_id' => '1', 'vehicle_class' => 'RSI_Mantis',
        'owner_id' => '102', 'killer' => ['name' => "Removed_Pilot_{$removed->id}", 'game_id' => '666'], 'reason' => 'Combat',
    ];

    $this->withToken($token)->postJson('/api/app/v1/kills', [
        'app_version' => '1.0.0', 'environment' => 'LIVE', 'pilot' => ['name' => "removed_pilot_{$removed->id}", 'game_id' => '666'], 'kills' => [$kill],
    ])->assertJsonValidationErrors(['pilot.name', 'kills.0.killer.name']);
    $this->actingAs($this->forger)->post('/verify', ['pilot' => 'Removed_Pilot_99'])->assertSessionHasErrors('pilot');

    expect($removed->fresh()->user_id)->toBeNull();
});
