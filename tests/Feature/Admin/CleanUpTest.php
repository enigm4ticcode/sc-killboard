<?php

use App\Enums\AuditAction;
use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Http\Middleware\OnlyAdmins;
use App\Jobs\FinishCleanUp;
use App\Models\AuditEntry;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\PlaceSighting;
use App\Models\Player;
use App\Models\Ship;
use App\Models\User;
use App\Services\AccountRemoval;
use App\Services\Kills\KillIngestor;
use App\Services\Kills\Moderation;
use App\Services\Kills\Standings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;

/*
| The forger reports as Forger_One (666), Vex as Sample_Vex (101) and Maru as Test-Maru (102). The limits in these tests
| are made up.
*/
beforeEach(function (): void {
    Queue::fake();
    $this->withoutVite();
    $this->freezeSecond();
    config()->set('killboard.counting', ['most_in_ten_minutes' => 1000, 'most_in_a_day' => 1000, 'most_of_one_victim_in_a_day' => 1000]);
    $this->admin = User::factory()->admin()->create(['name' => 'Full Admin']);
    $this->forger = User::factory()->create(['name' => 'Forger']);
    $this->vex = User::factory()->create(['name' => 'Vex']);
    $this->maru = User::factory()->create(['name' => 'Maru']);
    $this->actingAs($this->admin)->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
});

/**
 * What one app reports: that this killer destroyed a ship of the pilot with the number "owner".
 *
 * @param  array{string, string}  $pilot  name and game number
 * @param  array{string, string}  $killer
 */
function appReports(User $user, array $pilot, int $vehicle, array $killer, string $owner, ?int $minute = null): Kill
{
    app(KillIngestor::class)->ingest($user, [
        'app_version' => '1.0.0',
        'environment' => 'LIVE',
        'pilot' => ['name' => $pilot[0], 'game_id' => $pilot[1]],
        'kills' => [[
            'key' => hash('sha256', "vehicle {$vehicle}"),
            'destroyed_at' => now()->subHours(3)->addMinutes($minute ?? $vehicle)->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => (string) $vehicle,
            'vehicle_class' => 'RSI_Mantis',
            'owner_id' => $owner,
            'killer' => ['name' => $killer[0], 'game_id' => $killer[1]],
            'reason' => 'Combat',
        ]],
    ]);

    return Kill::query()->where('vehicle_id', (string) $vehicle)->sole();
}

/**
 * The board in words, to compare it with another one.
 *
 * @return array<int, string>
 */
function boardInWords(): array
{
    return Kill::query()->with(['killer', 'victim'])->get()->sortBy(fn (Kill $kill): int => (int) $kill->vehicle_id)->mapWithKeys(fn (Kill $kill): array => [
        (int) $kill->vehicle_id => implode(' ', [
            $kill->killer->name ?? 'nobody', 'destroyed', $kill->victim->name ?? $kill->victim_game_id, $kill->standing->value,
            $kill->suspicion->value ?? 'nothing', $kill->reports_count,
        ]),
    ])->all();
}

/**
 * What the board looks like after this, without leaving a trace of it.
 *
 * @return array<int, string>
 */
function boardAfter(callable $story): array
{
    DB::beginTransaction();

    try {
        $story();

        return boardInWords();
    } finally {
        DB::rollBack();
    }
}

/**
 * Does what waits in the queue, and what that puts there in turn, as a worker does: with nobody signed in.
 *
 * @return int how many jobs there were
 */
function finishInTheBackground(): int
{
    Auth::forgetGuards();

    for ($done = 0; ($job = Queue::pushed(FinishCleanUp::class)->get($done)) !== null; $done++) {
        $job->handle(app(Moderation::class));
    }

    return $done;
}

/**
 * Rows for a long history of the forger, about four a day: they alone reported most kills. Of every fifth one Maru says
 * that Vex did it, and every seventh one Maru has lost and confirmed.
 */
function longHistory(int $kills): void
{
    [$forger, $vex, $maru] = array_map(
        fn (string $name, User $user): Player => Player::factory()->for($user)->create(['name' => $name]),
        ['Forger_One', 'Sample_Vex', 'Test-Maru'], [test()->forger, test()->vex, test()->maru],
    );
    $ship = Ship::factory()->create();
    $first = (int) Kill::query()->max('id') + 1;
    $rows = $reports = [];

    foreach (range(1, $kills) as $number) {
        $at = now()->subDays(200)->addHours($number * 6);
        [$isSeen, $isConfirmed] = [$number % 5 === 0, $number % 5 !== 0 && $number % 7 === 0];
        $victim = $isConfirmed ? $maru : null;
        $rows[] = [
            'id' => $first + $number - 1, 'environment' => 'LIVE', 'vehicle_id' => (string) $number, 'destroyed_at' => $at->format('Y-m-d H:i:s.v'),
            'ship_id' => $ship->id, 'killer_id' => $forger->id, 'victim_id' => $victim?->id, 'victim_game_id' => $isConfirmed ? '102' : (string) (700 + $number % 3),
            'reason' => 'Combat', 'reports_count' => $isSeen || $isConfirmed ? 2 : 1,
            'standing' => ($isConfirmed ? KillStanding::Counted : KillStanding::Unconfirmed)->value, 'created_at' => $at, 'updated_at' => $at,
        ];

        foreach ([[test()->forger, $forger, ReporterRole::Killer], ...($isSeen ? [[test()->maru, $vex, ReporterRole::Witness]] : []),
            ...($isConfirmed ? [[test()->maru, $forger, ReporterRole::Victim]] : [])] as [$user, $killer, $role]) {
            $reports[] = [
                'kill_id' => $first + $number - 1, 'user_id' => $user->id, 'role' => $role->value, 'key' => hash('sha256', (string) $number), 'killer_id' => $killer->id,
                'victim_game_id' => $isConfirmed ? '102' : (string) (700 + $number % 3), 'is_trusted' => false,
                'payload' => json_encode(['reason' => 'Combat', 'vehicle_class' => $ship->class_name]), 'created_at' => $at, 'updated_at' => $at,
            ];
        }
    }

    foreach (array_chunk($rows, 50) as $some) {
        Kill::query()->insert($some);
    }

    foreach (array_chunk($reports, 50) as $some) {
        KillReport::query()->insert($some);
    }

    app(Standings::class)->judgeAgain('LIVE', $forger->id, now()->subDays(201), now());
}

function atOnce(): int
{
    return (new ReflectionClassConstant(Moderation::class, 'AT_ONCE'))->getValue();
}

it('removes the suspicious kills of an account and leaves the board as if they had never been there', function (): void {
    config()->set('killboard.counting', ['most_in_ten_minutes' => 1000, 'most_in_a_day' => 6, 'most_of_one_victim_in_a_day' => 2]);
    $tell = function (int $vehicle): void {
        match (true) {
            // Vex destroys ships too. One of them is suspicious, and the forger only saw it.
            $vehicle % 6 === 5 => appReports($this->vex, ['Sample_Vex', '101'], $vehicle, ['Sample_Vex', '101'], '900'),
            default => appReports($this->forger, ['Forger_One', '666'], $vehicle, ['Forger_One', '666'], ['102', '700', '701', '702'][$vehicle % 4]),
        };

        if ($vehicle % 6 === 5) {
            appReports($this->forger, ['Forger_One', '666'], $vehicle, ['Sample_Vex', '101'], '900');
        } elseif ($vehicle % 4 === 0) {
            appReports($this->maru, ['Test-Maru', '102'], $vehicle, ['Forger_One', '666'], '102');
        }
    };
    array_map($tell, range(1, 24));
    $isForgers = fn (Kill $kill): bool => $kill->killer->name === 'Forger_One' && $kill->isSuspicious();
    $suspicious = Kill::query()->with('killer')->get()->filter($isForgers)->map(fn (Kill $kill): int => (int) $kill->vehicle_id)->values()->all();
    $neverThere = boardAfter(function () use ($tell, $suspicious): void {
        KillReport::query()->delete();
        Kill::query()->delete();
        array_map($tell, array_diff(range(1, 24), $suspicious));
    });

    // Of both kinds, confirmed ones among them, and never those of Vex.
    expect(implode(' ', array_intersect_key(boardInWords(), array_flip($suspicious))))->toContain('too_many')->toContain('same_victim')->toContain('unconfirmed');
    $this->from('/admin')->delete("/admin/accounts/{$this->forger->id}/suspicious-kills")
        ->assertRedirect('/admin')->assertSessionHas('notice', count($suspicious).' kills gone from the board.');

    expect(boardInWords())->toBe($neverThere)
        ->and(implode(' ', $neverThere))->toContain('Sample_Vex destroyed 900 unconfirmed same_victim')->not->toContain('too_many')
        ->and(KillReport::query()->whereDoesntHave('kill')->count())->toBe(0)
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::KillsRemoved)
        ->account_id->toBe($this->forger->id)->actor_id->toBe($this->admin->id)->details->toBe(['kills' => count($suspicious)]);
    Queue::assertNotPushed(FinishCleanUp::class);
    $this->get("/admin/accounts/{$this->forger->id}")->assertOk();
});

it('removes one kill whoever has reported it, and judges the others of its pilot again', function (): void {
    config()->set('killboard.counting.most_of_one_victim_in_a_day', 1);
    $kill = appReports($this->forger, ['Forger_One', '666'], 1, ['Forger_One', '666'], '102');
    appReports($this->maru, ['Test-Maru', '102'], 1, ['Forger_One', '666'], '102');
    appReports($this->vex, ['Sample_Vex', '101'], 1, ['Forger_One', '666'], '102');
    $next = appReports($this->forger, ['Forger_One', '666'], 2, ['Forger_One', '666'], '102');
    $next = appReports($this->maru, ['Test-Maru', '102'], 2, ['Forger_One', '666'], '102');
    expect($kill->fresh())->reports_count->toBe(3)->standing->toBe(KillStanding::Counted)
        ->and($next->standing)->toBe(KillStanding::SameVictim);
    $this->get("/kills/{$kill->id}")->assertOk();

    // Back to the account the page of the kill was opened from.
    $this->get("/admin/kills/{$kill->id}?from={$this->maru->id}")->assertInertia(fn (Page $page) => $page->where('from', (string) $this->maru->id));
    $this->delete("/admin/kills/{$kill->id}?from={$this->maru->id}")
        ->assertRedirect("/admin/accounts/{$this->maru->id}")->assertSessionHas('notice', "Kill {$kill->id} is off the board.");

    expect($kill->fresh())->toBeNull()
        ->and(KillReport::query()->where('kill_id', $kill->id)->count())->toBe(0)
        ->and($next->fresh())->standing->toBe(KillStanding::Counted)->reports_count->toBe(2)
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::KillsRemoved)->account_id->toBeNull()->details->toBe(['kills' => 1, 'kill' => $kill->id]);
    $this->get("/kills/{$kill->id}")->assertNotFound();

    $this->delete("/admin/kills/{$kill->id}")->assertRedirect(route('admin'))->assertSessionHas('notice', "Kill {$kill->id} was gone already.");
    expect(AuditEntry::query()->count())->toBe(1);
});

it('leads back to the account that reported a removed kill first, when nothing says where somebody came from', function (?string $from): void {
    $kill = appReports($this->forger, ['Forger_One', '666'], 1, ['Forger_One', '666'], '102');
    appReports($this->maru, ['Test-Maru', '102'], 1, ['Forger_One', '666'], '102');

    $this->delete("/admin/kills/{$kill->id}".($from === null ? '' : "?from={$from}"))->assertRedirect("/admin/accounts/{$this->forger->id}");
})->with(['nothing' => null, 'something made up' => 'https://evil.example', 'a list' => '1&from[]=2']);

it('leads to the list of users when the account of a removed kill is gone with it', function (): void {
    $kill = appReports($this->forger, ['Forger_One', '666'], 1, ['Forger_One', '666'], '102');
    app(AccountRemoval::class)->remove($this->forger);
    $key = (string) KillReport::query()->sole()->former_account;

    $this->delete("/admin/kills/{$kill->id}?from={$key}")->assertRedirect(route('admin'));
});

it('judges the others again when the removed kill had one report only', function (): void {
    config()->set('killboard.counting.most_of_one_victim_in_a_day', 1);
    $kill = appReports($this->vex, ['Sample_Vex', '101'], 1, ['Sample_Vex', '101'], '700');
    $next = appReports($this->vex, ['Sample_Vex', '101'], 2, ['Sample_Vex', '101'], '700');
    expect($next->isSuspicious())->toBeTrue();

    $this->delete("/admin/kills/{$kill->id}")->assertSessionHas('notice', "Kill {$kill->id} is off the board.");

    expect(Kill::query()->sole())->id->toBe($next->id)->isSuspicious()->toBeFalse();
});

it('names every account that reported a kill, with whose app it was', function (): void {
    $kill = appReports($this->forger, ['Forger_One', '666'], 1, ['Forger_One', '666'], '102');
    appReports($this->maru, ['Test-Maru', '102'], 1, ['Forger_One', '666'], '102');
    appReports($this->vex, ['Sample_Vex', '101'], 1, ['Forger_One', '666'], '102');
    $this->maru->forceFill(['banned_at' => now()])->save();

    $reports = $this->get("/admin/kills/{$kill->id}")->assertOk()->inertiaProps('reports');

    expect(array_map(fn (array $report): array => [$report['account'], $report['name'], $report['isBanned'], $report['from']], $reports))->toBe([
        [(string) $this->forger->id, 'Forger', false, 'the killer’s own app'],
        [(string) $this->maru->id, 'Maru', true, 'the victim’s own app'],
        [(string) $this->vex->id, 'Vex', false, 'somebody else’s app'],
    ]);
});

it('does not find a kill that cannot be one', function (): void {
    $this->get('/admin/kills/'.str_repeat('9', 19))->assertNotFound();
    $this->get('/admin/kills/999999')->assertNotFound();
    $this->delete('/admin/kills/'.str_repeat('9', 19))->assertNotFound();
    $this->delete('/admin/kills/x')->assertNotFound();
});

it('takes back what somebody reported and keeps what others say', function (): void {
    appReports($this->forger, ['Forger_One', '666'], 1, ['Forger_One', '666'], '700');
    appReports($this->forger, ['Forger_One', '666'], 2, ['Forger_One', '666'], '102');
    appReports($this->maru, ['Test-Maru', '102'], 2, ['Forger_One', '666'], '102');
    appReports($this->vex, ['Sample_Vex', '101'], 3, ['Sample_Vex', '101'], '700');
    PlaceSighting::query()->create(['code' => 'made_up', 'name' => 'Made Up', 'name_key' => 'made up', 'user_id' => $this->forger->id]);
    PlaceSighting::query()->create(['code' => 'made_up', 'name' => 'Daymar', 'name_key' => 'daymar', 'user_id' => $this->maru->id]);

    $this->from('/admin')->delete("/admin/accounts/{$this->forger->id}/reports")
        ->assertRedirect('/admin')->assertSessionHas('notice', '2 reports taken back. 1 kill gone from the board.');

    expect(boardInWords())->toBe([2 => 'Forger_One destroyed Test-Maru unconfirmed nothing 1', 3 => 'Sample_Vex destroyed 700 unconfirmed nothing 1'])
        ->and(PlaceSighting::query()->pluck('user_id')->all())->toBe([$this->maru->id])
        ->and($this->forger->fresh())->not->toBeNull()
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::ReportsRemoved)->account_id->toBe($this->forger->id)->details->toBe(['reports' => 2, 'kills' => 1]);

    // Nothing is left to take back, and the log says nothing of a press that did nothing.
    $this->delete("/admin/accounts/{$this->forger->id}/reports")->assertSessionHas('notice', '0 reports taken back. 0 kills gone from the board.');
    $this->delete("/admin/accounts/{$this->forger->id}/suspicious-kills")->assertSessionHas('notice', '0 kills gone from the board.');
    expect(AuditEntry::query()->count())->toBe(1);
});

it('cleans up after an account that was deleted', function (): void {
    config()->set('killboard.counting.most_of_one_victim_in_a_day', 1);
    foreach ([1, 2, 3] as $vehicle) {
        appReports($this->forger, ['Forger_One', '666'], $vehicle, ['Forger_One', '666'], '700');
    }
    appReports($this->vex, ['Sample_Vex', '101'], 4, ['Sample_Vex', '101'], '700');
    app(AccountRemoval::class)->remove($this->forger);
    $former = KillReport::query()->whereNotNull('former_account')->firstOrFail()->former_account;

    $page = route('admin.accounts.show', $former);
    $this->from($page)->delete("/admin/accounts/{$former}/suspicious-kills")->assertRedirect($page)->assertSessionHas('notice', '2 kills gone from the board.');
    expect(array_keys(boardInWords()))->toBe([1, 4]);

    // Nothing is left of that account now, so its page is gone.
    $this->from($page)->delete("/admin/accounts/{$former}/reports")->assertRedirect(route('admin'))->assertSessionHas('notice', '1 report taken back. 1 kill gone from the board.');
    expect(array_keys(boardInWords()))->toBe([4])
        // The log has numbers only, so it does not say whose they were.
        ->and(AuditEntry::query()->orderBy('id')->get()->map(fn (AuditEntry $entry): array => [$entry->account_id, $entry->details])->all())
        ->toBe([[null, ['kills' => 2]], [null, ['reports' => 1, 'kills' => 1]]]);

    // Nothing leads to that account any more.
    $this->get("/admin/accounts/{$former}")->assertNotFound();
});

it('goes on in the background with a long list of reports, and ends as if it had been done at once', function (): void {
    config()->set('killboard.counting', ['most_in_ten_minutes' => 1000, 'most_in_a_day' => 1000, 'most_of_one_victim_in_a_day' => 1]);
    $reports = 2 * atOnce() + 10;
    longHistory($reports);
    PlaceSighting::query()->create(['code' => 'made_up', 'name' => 'Made Up', 'name_key' => 'made up', 'user_id' => $this->forger->id]);
    $inOneGo = boardAfter(fn () => app(Moderation::class)->removeReports($this->forger->killReports()->firstOrFail()));
    $neverThere = boardAfter(function (): void {
        $this->forger->killReports()->delete();
        Kill::query()->whereDoesntHave('reports')->delete();
        // What is left of the others: seen by Maru, or told by Maru as the victim.
        Kill::query()->whereRelation('reports', 'role', ReporterRole::Witness)->update(['killer_id' => Player::findByName('Sample_Vex')->id]);
        Kill::query()->update(['reports_count' => 1, 'standing' => KillStanding::Unconfirmed, 'suspicion' => null]);
        Player::query()->get()->each(fn (Player $player) => app(Standings::class)->judgeAgain('LIVE', $player->id, now()->subDays(201), now()));
    });

    $this->delete("/admin/accounts/{$this->forger->id}/reports")
        ->assertSessionHas('notice', fn (string $notice): bool => str_starts_with($notice, atOnce().' reports taken back.')
            && str_ends_with($notice, ' '.(atOnce() + 10).' more follow within minutes. Load this page again to see how far it is.'));
    expect($this->forger->killReports()->count())->toBe(atOnce() + 10)->and(PlaceSighting::query()->count())->toBe(1);
    Queue::assertPushed(FinishCleanUp::class, fn (FinishCleanUp $job): bool => $job->adminId === $this->admin->id
        && $job->account === (string) $this->forger->id && $job->killIds === null);

    expect(finishInTheBackground())->toBe(2)
        ->and($this->forger->killReports()->count())->toBe(0)
        ->and(boardInWords())->toBe($inOneGo)->toBe($neverThere)->not->toBeEmpty()
        ->and(implode(' ', $inOneGo))->toContain('Sample_Vex')->toContain('Forger_One')
        ->and(PlaceSighting::query()->count())->toBe(0);

    // Every part is in the log, and by whom, although nobody was signed in for it.
    $log = AuditEntry::query()->get();
    expect($log)->toHaveCount(3)
        ->and($log->pluck('actor_id')->unique()->all())->toBe([$this->admin->id])
        ->and($log->pluck('account_id')->unique()->all())->toBe([$this->forger->id])
        ->and($log->sum('details.reports'))->toBe($reports)
        ->and($log->sum('details.kills'))->toBe($reports - count($inOneGo));
});

it('goes on in the background with a long list of suspicious kills, and ends as if they had never been there', function (): void {
    // Most of the kills are suspicious with this.
    config()->set('killboard.counting', ['most_in_ten_minutes' => 1000, 'most_in_a_day' => 1, 'most_of_one_victim_in_a_day' => 1000]);
    longHistory(2 * atOnce());
    $suspicious = Kill::query()->suspicious()->pluck('id');
    $left = $suspicious->count() - atOnce();
    $neverThere = array_diff_key(boardInWords(), array_flip(Kill::query()->whereKey($suspicious)->pluck('vehicle_id')->all()));
    expect($left)->toBeGreaterThan(1)->toBeLessThan(atOnce())->and($neverThere)->not->toBeEmpty();

    $this->delete("/admin/accounts/{$this->forger->id}/suspicious-kills")
        ->assertSessionHas('notice', atOnce()." kills gone from the board. {$left} more follow within minutes. Load this page again to see how far it is.");
    // Those that wait are still suspicious: the newest went first.
    expect(Kill::query()->suspicious()->orderBy('id')->pluck('id')->all())->toBe($suspicious->sort()->take($left)->values()->all());

    expect(finishInTheBackground())->toBe(1)
        ->and(boardInWords())->toBe($neverThere)
        ->and(AuditEntry::query()->orderBy('id')->get()->map(fn (AuditEntry $entry): array => [$entry->actor_id, $entry->account_id, $entry->details])->all())
        ->toBe([[$this->admin->id, $this->forger->id, ['kills' => atOnce()]], [$this->admin->id, $this->forger->id, ['kills' => $left]]]);
});

it('goes on in the background for an account that was deleted, too', function (string $what): void {
    config()->set('killboard.counting', ['most_in_ten_minutes' => 1000, 'most_in_a_day' => 1, 'most_of_one_victim_in_a_day' => 1000]);
    longHistory(2 * atOnce());
    app(AccountRemoval::class)->remove($this->forger);
    $former = KillReport::query()->whereNotNull('former_account')->firstOrFail()->former_account;

    $this->delete("/admin/accounts/{$former}/{$what}")->assertRedirect();
    expect(finishInTheBackground())->toBe(1)
        ->and($what === 'reports' ? KillReport::query()->where('former_account', $former)->count() : Kill::query()->suspicious()->where('reports_count', 1)->count())->toBe(0)
        ->and(AuditEntry::query()->pluck('actor_id')->all())->toBe([$this->admin->id, $this->admin->id]);
})->with(['reports', 'suspicious-kills']);

it('goes on when the account is deleted while the rest waits', function (): void {
    longHistory(2 * atOnce());
    $this->delete("/admin/accounts/{$this->forger->id}/reports")->assertRedirect();
    app(AccountRemoval::class)->remove($this->forger);

    expect(finishInTheBackground())->toBe(1)
        ->and(KillReport::query()->whereNotNull('former_account')->count())->toBe(0)
        ->and(Kill::query()->whereDoesntHave('reports')->count())->toBe(0);
});

it('misses nothing that is gone already when a job runs a second time', function (): void {
    $kill = appReports($this->forger, ['Forger_One', '666'], 1, ['Forger_One', '666'], '700');
    $jobs = [
        new FinishCleanUp($this->admin->id, (string) $this->forger->id, [$kill->id, 999999]),
        new FinishCleanUp($this->admin->id, null, [$kill->id]),
        new FinishCleanUp($this->admin->id, (string) $this->forger->id),
        new FinishCleanUp($this->admin->id, null),
    ];

    foreach ($jobs as $job) {
        app()->call([$job, 'handle']);
    }

    expect(Kill::query()->count())->toBe(0)->and(AuditEntry::query()->sole()->details)->toBe(['kills' => 1]);
    Queue::assertNotPushed(FinishCleanUp::class);
});
