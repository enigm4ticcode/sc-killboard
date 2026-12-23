<?php

use App\Enums\BanLength;
use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Http\Middleware\OnlyAdmins;
use App\Jobs\PostKills;
use App\Models\DiscordChannel;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Models\User;
use App\Services\AccountRemoval;
use App\Services\Board;
use App\Services\Kills\Moderation;
use App\Services\Kills\Pilots;
use App\Services\Kills\SuspiciousAccounts;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\View\View;
use Inertia\Testing\AssertableInertia as Page;

require_once __DIR__.'/Discord/discord.php';

/*
| The kills of a banned pilot are nowhere on the board while the ban lasts. Vex is the one who is banned, Maru a pilot
| who lost ships to Vex and destroyed one of Vex's, and Nyx one who has nothing to do with it.
*/
beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->travelTo('2026-03-10 12:00:00');
    $this->vex = User::factory()->create(['name' => 'Vex']);
    [$ofVex, $ofMaru, $ofNyx] = Organization::factory()->count(3)->create()->all();
    $this->vexPilot = Player::factory()->for($ofVex)->create(['name' => 'Sample_Vex', 'user_id' => $this->vex->id]);
    $this->maruPilot = Player::factory()->for($ofMaru)->create(['name' => 'Test-Maru']);
    $nyxPilot = Player::factory()->for($ofNyx)->create(['name' => 'Nyx']);
    [$mantis, $arrow] = Ship::factory()->count(2)->create()->all();

    $at = fn (int $killer, int $victim, int $hoursAgo, array $with = []): array => [
        'killer_id' => $killer, 'victim_id' => $victim, 'ship_id' => $mantis->id, 'killer_ship_id' => $arrow->id, 'destroyed_at' => now()->subHours($hoursAgo), ...$with,
    ];
    [$vex, $maru, $nyx] = [$this->vexPilot->id, $this->maruPilot->id, $nyxPilot->id];
    $this->hidden = [
        Kill::factory()->create($at($vex, $maru, 1)),
        Kill::factory()->unconfirmed()->create($at($vex, $maru, 2)),
        Kill::factory()->unconfirmed()->create($at($vex, $nyx, 3, ['system' => 'Pyro', 'place' => 'Ruin Station', 'ship_id' => Ship::factory()->create(['length' => 300])->id])),
        Kill::factory()->create($at($vex, $maru, 4, ['standing' => KillStanding::TooMany])),
        Kill::factory()->testServer()->create($at($vex, $maru, 5)),
    ];
    $this->shown = [
        Kill::factory()->create($at($maru, $vex, 6)),
        Kill::factory()->unconfirmed()->create($at($nyx, $maru, 7)),
        Kill::factory()->unconfirmed()->create($at($maru, $nyx, 8, ['killer_id' => null])),
    ];
    $this->pages = [
        '/', '/kills', '/kills?system=Pyro', '/kills?system=Stanton', "/kills/{$this->shown[0]->id}", '/leaderboards', '/leaderboards?kills=confirmed',
        '/players/Sample_Vex', '/players/Sample_Vex?show=kills', '/players/Sample_Vex?show=losses', '/players/Test-Maru', '/players/Test-Maru?show=losses', '/players/Nyx',
        route('organizations.show', $ofVex, absolute: false), route('organizations.show', [$ofMaru, 'show' => 'losses'], absolute: false), "/ships/{$mantis->class_name}", "/ships/{$arrow->class_name}?show=kills",
        '/systems/Stanton', '/systems/Stanton/Daymar', '/systems/Pyro', '/systems/Pyro/Ruin Station', '/search?q=Pyro', '/search?q=Vex', '/search/suggestions?q=Ruin', '/live',
        '/sitemap.xml', '/sitemap-places-1.xml',
    ];
});

/**
 * What everybody sees on all of these pages, by address: the answer, and what it was made of. The label on the page of
 * a banned pilot is left out, because without a ban nothing is like it.
 *
 * @return array<string, array{int, mixed}>
 */
function everyPage(bool $isBuiltAnew = true): array
{
    if ($isBuiltAnew) {
        Cache::flush();
        Cache::store(config('killboard.cache_store'))->flush();
    }

    return collect(test()->pages)->mapWithKeys(function (string $address): array {
        $answer = test()->get($address);
        $page = $answer->original instanceof View ? json_decode(json_encode($answer->original->getData()['page']['props']), true) : $answer->getContent();

        return [$address => [$answer->status(), $answer->status() === 200 ? (is_array($page) ? Arr::except($page, 'ban') : $page) : null]];
    })->all();
}

function reportedByVex(Kill $kill, ReporterRole $role = ReporterRole::Killer, ?Player $as = null): void
{
    $kill->reports()->create([
        'user_id' => test()->vex->id, 'role' => $role, 'key' => hash('sha256', "vex {$kill->id}"),
        'killer_id' => ($as ?? test()->vexPilot)->id, 'victim_game_id' => $kill->victim_game_id, 'is_trusted' => false, 'payload' => [],
    ]);
}

function banVex(BanLength $length = BanLength::Forever): void
{
    app(Moderation::class)->ban(test()->vex->fresh(), $length);
}

it('shows every page during a ban as if the kills of the banned pilot had never been, and as before when it is taken back', function (): void {
    $before = everyPage();
    banVex();
    $during = everyPage();
    app(Moderation::class)->unban($this->vex->fresh());
    $after = everyPage();
    Kill::query()->whereKey(array_column($this->hidden, 'id'))->delete();
    $without = everyPage();

    expect($during)->toBe($without)->not->toBe($before)->and($after)->toBe($before)
        ->and(array_filter($before, fn (array $page): bool => $page[0] !== 200))->toBe([])
        // To be sure that the pages say anything about these kills at all.
        ->and($before['/systems/Pyro'][0])->toBe(200)->and($during['/systems/Pyro'][0])->toBe(404)
        ->and($before['/leaderboards?kills=confirmed'])->not->toBe($during['/leaderboards?kills=confirmed'])
        ->and($before['/leaderboards'])->not->toBe($during['/leaderboards'])
        ->and(array_filter($during, fn (array $page): bool => $page[0] >= 500))->toBe([]);
});

it('hides the page of each kill, and shows it again the moment the ban ends by itself', function (): void {
    banVex(BanLength::OneDay);

    foreach ($this->hidden as $kill) {
        $this->get("/kills/{$kill->id}")->assertNotFound();
    }
    foreach ($this->shown as $kill) {
        $this->get("/kills/{$kill->id}")->assertOk();
    }

    $this->travel(86399)->seconds();
    $this->get("/kills/{$this->hidden[0]->id}")->assertNotFound();
    $this->travel(1)->seconds();
    $this->get("/kills/{$this->hidden[0]->id}")->assertOk();
});

it('tells the pages that are kept, at once or within a minute', function (): void {
    $board = app(Board::class);
    expect(everyPage()['/sitemap-places-1.xml'][1])->toContain('Pyro');
    $this->travel(5)->seconds();
    banVex();

    expect($board->feed('/kills')['data'])->toHaveCount(3)
        ->and($board->pilotFacts($this->vexPilot)['tally']['kills']['total'])->toBe(0)
        ->and($board->pilotFacts($this->maruPilot)['tally']['losses']['total'])->toBe(1)
        ->and($board->organizationFacts($this->vexPilot->organization)['pilots'])->toBe([])
        ->and($board->placeFeed('Pyro', 'Ruin Station', '/', null)['data'])->toBe([])
        ->and($this->get('/sitemap-places-1.xml')->assertOk()->getContent())->not->toContain('Pyro');

    $this->travel(61)->seconds();
    expect(array_column($board->rankings('unconfirmed', 'week')['pilots'], 'kills'))->toBe([1])
        ->and($board->rankings('confirmed', 'week')['pilots'])->toHaveCount(1)
        ->and($board->activity()['kills'])->toBe(3)
        ->and($board->placeFacts('Pyro', null)['tally']['all']['total'])->toBe(0);

    app(Moderation::class)->unban($this->vex->fresh());
    expect($board->feed('/kills')['data'])->toHaveCount(8)
        ->and($board->pilotFacts($this->vexPilot)['tally']['kills']['total'])->toBe(4)
        ->and($board->organizationFacts($this->vexPilot->organization)['pilots'])->toHaveCount(1);
});

/**
 * What the page of Vex's pilot says about a ban, as anybody sees it.
 *
 * @return array{isProven: bool}|null
 */
function labelOfVex(): ?array
{
    return test()->get('/players/'.test()->vexPilot->fresh()->name)->assertOk()->inertiaProps('ban');
}

it('says on the page of a banned pilot that there is a ban, and whether the pilot can be somebody else’s', function (bool $isVerified): void {
    $this->vexPilot->update(['verified_at' => $isVerified ? now() : null]);
    expect(labelOfVex())->toBeNull();

    banVex(BanLength::OneDay);
    expect(labelOfVex())->toBe(['isProven' => $isVerified])
        ->and($this->get('/players/Test-Maru')->inertiaProps('ban'))->toBeNull();

    $this->travel(25)->hours();
    expect(labelOfVex())->toBeNull();

    banVex();
    expect(labelOfVex())->toBe(['isProven' => $isVerified]);
    app(Moderation::class)->unban($this->vex->fresh());
    expect(labelOfVex())->toBeNull();
})->with(['the pilot was verified' => [true], 'nobody has shown whose the pilot is' => [false]]);

it('changes the label, the numbers and the list together when a ban ends by itself', function (int $before, int $after): void {
    banVex(BanLength::OneDay);
    $seen = function (): array {
        $page = $this->get('/players/Sample_Vex?show=kills')->assertOk();

        return [$page->inertiaProps('ban') !== null, $page->inertiaProps('tally.kills.total'), count($page->inertiaProps('feed.data'))];
    };

    $this->travel(86400 - $before)->seconds();
    expect($seen())->toBe([true, 0, 0]);
    $this->travel($before + $after)->seconds();
    expect($seen())->toBe([false, 4, 5])->and($seen())->toBe([false, 4, 5]);
})->with(['the numbers are still fresh' => [5, 1], 'the numbers are old, but would be shown once more' => [30, 500]]);

it('says nothing of a ban when the false kills are gone and nobody has verified the pilot', function (): void {
    Kill::query()->where('killer_id', $this->vexPilot->id)->whereKeyNot($this->hidden[0]->id)->delete();
    reportedByVex($this->hidden[0]);
    expect(labelOfVex())->toBeNull();

    $this->artisan('reports:remove', ['kill' => $this->hidden[0]->id, '--ban' => true, '--force' => true])->assertSuccessful();

    expect($this->vex->fresh()->isBanned())->toBeTrue()->and($this->vexPilot->fresh()->user_id)->toBe($this->vex->id)->and(labelOfVex())->toBeNull();
    Cache::store(config('killboard.cache_store'))->flush();
    $this->vexPilot->update(['verified_at' => now()]);
    app(Moderation::class)->unban($this->vex->fresh());
    banVex();
    expect(labelOfVex())->toBe(['isProven' => true]);
});

it('takes the label off a pilot that is no longer the banned person’s', function (Closure $changesHands): void {
    banVex();
    expect(labelOfVex())->not->toBeNull();

    $changesHands();

    expect(labelOfVex())->toBeNull();
})->with([
    'the owner has verified the pilot' => [function (): void {
        Http::fake(['robertsspaceindustries.com/*' => Http::response(rsiProfilePage(name: 'Sample_Vex', bio: '[sc-killboard:ABCDEFGHJK]'))]);
        test()->actingAs(User::factory()->create(['rsi_code' => 'ABCDEFGHJK']))->post('/verify', ['pilot' => 'Sample_Vex'])->assertSessionHas('status', 'verify.done');
    }],
    'an admin has released the pilot' => [fn () => app(Moderation::class)->release(test()->vexPilot->fresh())],
    'the pilot was taken off the board' => [fn () => app(Moderation::class)->anonymize(test()->vexPilot->fresh())],
]);

it('keeps the label when the banned person deletes the account', function (): void {
    $this->vexPilot->update(['verified_at' => now()]);
    banVex();

    app(AccountRemoval::class)->remove($this->vex->fresh());

    expect(labelOfVex())->toBe(['isProven' => true]);
});

it('says on their own page what the board says, and why', function (): void {
    banVex();

    $this->actingAs($this->vex->fresh())->get('/account')->assertInertia(fn (Page $page) => $page
        ->where('pilots.0.kills', ['total' => 0, 'confirmed' => 0])->where('auth.ban', ['until' => null]));
    expect(__('site.ban.text_forever'))->toContain('hidden')->and(__('site.ban.text_until'))->toContain('hidden');
});

it('shows the admins what is hidden, and keeps suspicious kills on their list', function (): void {
    foreach ($this->hidden as $kill) {
        reportedByVex($kill);
    }
    $suspicious = app(SuspiciousAccounts::class)->most(10);
    expect($suspicious)->toHaveCount(1);
    banVex();
    $this->actingAs(User::factory()->admin()->create())->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);

    expect(app(SuspiciousAccounts::class)->most(10))->toEqual([[...$suspicious[0], 'isBanned' => true]]);
    $this->get("/admin/accounts/{$this->vex->id}")->assertInertia(fn (Page $page) => $page->has('newest', 5)->where('suspiciousCount', 1));
    $this->get("/admin/kills/{$this->hidden[0]->id}")->assertInertia(fn (Page $page) => $page->where('hasPage', false)->where('isHidden', true));
    $this->get("/admin/kills/{$this->shown[0]->id}")->assertInertia(fn (Page $page) => $page->where('hasPage', true)->where('isHidden', false));
    $noKill = Kill::factory()->atControls()->create(['killer_id' => $this->maruPilot->id]);
    $this->get("/admin/kills/{$noKill->id}")->assertInertia(fn (Page $page) => $page->where('hasPage', false)->where('isHidden', false));
});

it('hides what the banned account had reported as somebody else, and none of the kills of the pilot’s owner', function (): void {
    $maru = User::factory()->create(['name' => 'Maru']);
    [$forged, $lostTo, $claimedAsAnother] = Kill::factory()->unconfirmed()->count(3)->create(['killer_id' => $this->vexPilot->id])->all();
    reportedByVex($forged);
    reportedByVex($lostTo, ReporterRole::Victim);
    reportedByVex($claimedAsAnother, as: Player::factory()->create(['user_id' => $this->vex->id]));
    banVex();

    // The pilot was never Vex's: the owner shows it on the RSI profile.
    app(Pilots::class)->award($maru, 'Sample_Vex');

    $this->get("/kills/{$forged->id}")->assertNotFound();
    foreach ([$this->hidden[0], $lostTo, $claimedAsAnother] as $kill) {
        $this->get("/kills/{$kill->id}")->assertOk();
    }

    $this->artisan('pilots:release', ['name' => 'Sample_Vex'])->expectsOutputToContain("/admin/accounts/{$this->vex->id}")->assertSuccessful();
    $this->get("/kills/{$forged->id}")->assertOk();
});

it('shows the kills of the pilot’s owner also when the owner has left', function (Closure $leaves): void {
    $maru = User::factory()->create(['name' => 'Maru']);
    reportedByVex($this->hidden[1]);
    banVex();
    app(Pilots::class)->award($maru, 'Sample_Vex');

    $leaves($maru);

    expect($this->vexPilot->fresh())->user_id->toBeNull()->verified_at->toBeNull();
    $this->get("/kills/{$this->hidden[0]->id}")->assertOk();
    $this->get("/kills/{$this->hidden[1]->id}")->assertNotFound();
})->with([
    'the account is deleted' => [fn (User $owner) => app(AccountRemoval::class)->remove($owner)],
    'the pilot is taken off the board' => [fn (User $owner) => app(Moderation::class)->anonymize($owner->players()->sole())],
]);

it('tells the pages that are kept when the pilot turns out to be somebody else’s', function (Closure $isGivenBack): void {
    banVex();
    $losses = fn (): int => app(Board::class)->pilotFacts($this->maruPilot)['tally']['losses']['total'];
    expect($losses())->toBe(1);

    $isGivenBack();

    expect($losses())->toBe(4);
})->with([
    'the owner verifies it' => [function (): void {
        Http::fake(['robertsspaceindustries.com/*' => Http::response(rsiProfilePage(name: 'Sample_Vex', bio: '[sc-killboard:ABCDEFGHJK]'))]);
        test()->actingAs(User::factory()->create(['rsi_code' => 'ABCDEFGHJK']))->post('/verify', ['pilot' => 'Sample_Vex'])->assertSessionHas('status', 'verify.done');
    }],
    'an admin releases it' => [fn () => app(Moderation::class)->release(test()->vexPilot->fresh())],
]);

it('posts no hidden kill in Discord when the ban began while the message waited', function (): void {
    fakeDiscord();
    $channel = DiscordChannel::factory()->create();
    $post = fn (array $kills): mixed => app()->call([new PostKills($channel->id, $kills), 'handle']);
    banVex();

    $post([$this->hidden[0]->id]);
    expect(messagesTo())->toBe([]);

    $post([$this->hidden[0]->id, $this->shown[0]->id]);
    expect(json_encode(messagesTo(), JSON_UNESCAPED_SLASHES))->toContain("/kills/{$this->shown[0]->id}")->not->toContain("/kills/{$this->hidden[0]->id}");
});

it('leads nobody to a hidden kill from the page of the app', function (): void {
    $this->vex->createToken('PC', ['report-kills']);
    reportedByVex($this->hidden[0]);
    $firstKill = fn () => $this->actingAs($this->vex->fresh())->get('/app')->assertOk()->original->getData()['page']['props']['progress'];
    expect($firstKill()['firstKillUrl'])->toStartWith('/kills/');

    banVex();

    expect($firstKill())->toBe(['connected' => true, 'firstKillUrl' => null]);
});

it('keeps judging the kills that are hidden, so that a ban makes nobody’s record clean', function (): void {
    config()->set('killboard.counting.most_of_one_victim_in_a_day', 2);
    $this->travelTo('2026-03-20 12:00:00');
    $maru = User::factory()->create(['name' => 'Maru']);
    $report = fn (User $user, array $pilot, string $vehicle) => $this->withToken($user->createToken('PC', ['report-kills'])->plainTextToken)
        ->postJson('/api/app/v1/kills', [
            'app_version' => '1.0.0', 'environment' => 'LIVE', 'pilot' => ['name' => $pilot[0], 'game_id' => $pilot[1]],
            'kills' => [[
                'key' => hash('sha256', "{$pilot[0]} {$vehicle}"), 'destroyed_at' => now()->format('Y-m-d\TH:i:s.v\Z'), 'vehicle_id' => $vehicle,
                'vehicle_class' => 'RSI_Mantis', 'owner_id' => '102', 'killer' => ['name' => 'Sample_Vex', 'game_id' => '101'], 'reason' => 'Combat',
            ]],
        ]);

    foreach (['1', '2'] as $vehicle) {
        $report($this->vex, ['Sample_Vex', '101'], $vehicle)->assertJsonPath('results.0.status', 'recorded');
        app('auth')->forgetGuards();
        $report($maru, ['Test-Maru', '102'], $vehicle)->assertJsonPath('results.0.status', 'confirmed');
        app('auth')->forgetGuards();
    }
    banVex(BanLength::OneDay);

    // Maru did nothing wrong: the app hears that the kill is stored, and gets no address that leads nowhere.
    $report($maru, ['Test-Maru', '102'], '3')->assertJsonPath('results.0.status', 'recorded')->assertJsonPath('results.0.kill_url', null)->assertJsonMissingPath('ban');
    $third = Kill::query()->where('vehicle_id', '3')->sole();
    expect($third->isSuspicious())->toBeTrue();
    $this->get("/kills/{$third->id}")->assertNotFound();

    $this->travel(25)->hours();
    app('auth')->forgetGuards();
    $report($maru, ['Test-Maru', '102'], '3')->assertJsonPath('results.0.status', 'duplicate')->assertJsonPath('results.0.kill_url', route('kills.show', $third->id));
});
