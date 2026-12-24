<?php

use App\Enums\BanLength;
use App\Enums\HoldDelay;
use App\Jobs\PostKills;
use App\Jobs\ReleaseHeldKills;
use App\Models\DiscordChannel;
use App\Models\HeldKill;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Protection;
use App\Models\Ship;
use App\Models\User;
use App\Services\AccountRemoval;
use App\Services\Board;
use App\Services\Kills\Moderation;
use App\Services\Kills\Pilots;
use App\Services\Kills\Protections;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;

require_once __DIR__.'/pages.php';

/*
| The kills a protected player is part of appear later. Vex is the one who can be protected, Maru and Nyx are others.
*/
beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->travelTo('2026-03-10 12:00:00');
    [$ofVex, $ofMaru, $ofNyx] = Organization::factory()->count(3)->create()->all();
    $this->vex = User::factory()->create(['name' => 'Vex']);
    $this->maru = User::factory()->create(['name' => 'Maru']);
    $this->vexPilot = Player::factory()->for($ofVex)->create(['name' => 'Sample_Vex', 'user_id' => $this->vex->id]);
    $this->maruPilot = Player::factory()->for($ofMaru)->create(['name' => 'Test-Maru', 'user_id' => $this->maru->id]);
    $this->nyxPilot = Player::factory()->for($ofNyx)->create(['name' => 'Nyx']);
    [$this->mantis, $this->arrow] = Ship::factory()->count(2)->create()->all();

    // Without a victim too: nobody knows whose ship it was, as long as the owner's app has reported nothing.
    $this->others = [
        killAgo(5, $this->maruPilot, $this->nyxPilot),
        killAgo(3, $this->nyxPilot, null, ['standing' => 'unconfirmed']),
        killAgo(50, $this->vexPilot, $this->maruPilot),
        killAgo(180, $this->nyxPilot, $this->vexPilot),
    ];
    $this->pages = pagesWithKills($this->others[0], $ofVex, $ofMaru, $this->mantis, $this->arrow);
});

function killAgo(float $minutes, ?Player $killer, ?Player $victim, array $with = []): Kill
{
    return Kill::factory()->create([
        'killer_id' => $killer?->id, 'victim_id' => $victim?->id, 'ship_id' => test()->mantis->id, 'killer_ship_id' => test()->arrow->id,
        'destroyed_at' => now()->subMilliseconds((int) ($minutes * 60000)), ...$with,
    ]);
}

function protect(User $user, HoldDelay $delay = HoldDelay::HalfHour, int $days = 30): Protection
{
    return Protection::factory()->for($user)->create(['delay' => $delay, 'ends_at' => now()->addDays($days)]);
}

/**
 * The kills that are on the board now, of those given.
 *
 * @param  list<Kill>  $kills
 * @return list<int> their places in the list
 */
function shownOf(array $kills): array
{
    return array_keys(array_filter($kills, fn (Kill $kill): bool => test()->get("/kills/{$kill->id}")->status() === 200));
}

it('shows every page as if the held kills had never been, and as before when nobody is protected', function (Closure $who, Closure $held): void {
    $kills = $held();
    $before = everyPage();
    $protections = array_map(protect(...), $who());
    $during = everyPage();
    array_map(fn (Protection $protection) => $protection->delete(), $protections);
    $after = everyPage();
    Kill::query()->whereKey(array_column($kills, 'id'))->delete();
    $without = everyPage();

    expect($during)->toBe($without)->not->toBe($before)->and($after)->toBe($before)
        ->and(array_filter($before, fn (array $page): bool => $page[0] !== 200))->toBe([])
        // To be sure that the pages say anything about these kills at all.
        ->and($during['/systems/Pyro'][0])->toBe(404)
        ->and($before['/leaderboards'])->not->toBe($during['/leaderboards'])
        ->and(array_filter($during, fn (array $page): bool => $page[0] >= 500))->toBe([]);
})->with([
    'the killer is protected' => [fn (): array => [test()->vex], fn (): array => [
        killAgo(10, test()->vexPilot, test()->maruPilot),
        killAgo(20, test()->vexPilot, test()->nyxPilot, ['standing' => 'unconfirmed', 'system' => 'Pyro', 'place' => 'Ruin Station']),
        killAgo(15, test()->vexPilot, null, ['standing' => 'unconfirmed']),
        killAgo(12, test()->vexPilot, test()->maruPilot, ['environment' => 'PTU']),
    ]],
    'the victim is protected' => [fn (): array => [test()->vex], fn (): array => [
        killAgo(10, test()->maruPilot, test()->vexPilot),
        killAgo(20, test()->nyxPilot, test()->vexPilot, ['standing' => 'unconfirmed', 'system' => 'Pyro', 'place' => 'Ruin Station']),
        killAgo(15, null, test()->vexPilot, ['standing' => 'unconfirmed']),
    ]],
    'both are protected' => [fn (): array => [test()->vex, test()->maru], fn (): array => [
        test()->others[0],
        killAgo(10, test()->vexPilot, test()->maruPilot),
        killAgo(20, test()->maruPilot, test()->vexPilot, ['standing' => 'unconfirmed', 'system' => 'Pyro', 'place' => 'Ruin Station']),
    ]],
]);

it('holds a kill for as long as was chosen, from the time of the kill', function (HoldDelay $delay, int $minutes): void {
    protect($this->vex, $delay);
    $kills = [killAgo($minutes, $this->vexPilot, $this->maruPilot), killAgo($minutes - 0.001, $this->vexPilot, $this->maruPilot), killAgo($minutes - 0.001, $this->maruPilot, $this->vexPilot)];

    expect(shownOf($kills))->toBe([0]);
    $this->travel(1)->seconds();
    expect(shownOf($kills))->toBe([0, 1, 2]);
})->with([
    '15 minutes' => [HoldDelay::QuarterHour, 15],
    '30 minutes' => [HoldDelay::HalfHour, 30],
    '1 hour' => [HoldDelay::OneHour, 60],
    '2 hours' => [HoldDelay::TwoHours, 120],
    '3 hours' => [HoldDelay::ThreeHours, 180],
    '6 hours' => [HoldDelay::SixHours, 360],
    '12 hours' => [HoldDelay::TwelveHours, 720],
    '24 hours' => [HoldDelay::OneDay, 1440],
]);

it('has every delay there is in the test above', function (): void {
    expect(HoldDelay::cases())->toHaveCount(8);
});

it('goes by the delay of each player when several are protected', function (): void {
    protect($this->vex, HoldDelay::QuarterHour);
    protect($this->maru, HoldDelay::OneHour);
    $of = fn (Player $pilot): Kill => killAgo(20, $pilot, null);

    expect(shownOf([$of($this->vexPilot), $of($this->maruPilot), $of($this->nyxPilot)]))->toBe([0, 2]);
});

it('asks once in a request who is protected, and nothing more while nobody is', function (): void {
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += (int) str_contains($query->sql, 'from "protections"');
    });

    expect(Kill::query()->notHeld()->toSql())->toBe(Kill::query()->toSql())->and(Kill::query()->held()->exists())->toBeFalse()->and($asked)->toBe(1);

    // On another machine, or by another process of this one.
    DB::table('protections')->insert(['user_id' => $this->vex->id, 'delay' => '1h', 'ends_at' => now()->addDay()]);
    app()->forgetScopedInstances();
    expect(Kill::query()->held()->pluck('id')->all())->toBe([$this->others[2]->id])->and($asked)->toBe(2);

    // One that ends in the middle of a request ends there too.
    $this->travel(1)->days();
    killAgo(1, $this->vexPilot, null);
    expect(Kill::query()->held()->exists())->toBeFalse()->and($asked)->toBe(2);
});

it('shows a kill when the protection ends before its delay is over', function (): void {
    Protection::factory()->for($this->vex)->create(['delay' => HoldDelay::OneDay, 'ends_at' => now()->addMinutes(10)]);
    $kill = killAgo(1, $this->vexPilot, $this->maruPilot);

    $this->travel(599)->seconds();
    expect(shownOf([$kill]))->toBe([]);
    $this->travel(1)->seconds();
    expect(shownOf([$kill]))->toBe([0]);
});

it('goes by the longer delay when both pilots are protected', function (): void {
    protect($this->vex, HoldDelay::QuarterHour);
    protect($this->maru, HoldDelay::OneHour);
    $kill = killAgo(20, $this->vexPilot, $this->maruPilot);

    expect(shownOf([$kill]))->toBe([]);
    $this->travel(40)->minutes();
    expect(shownOf([$kill]))->toBe([0]);
});

it('keeps a kill hidden while a ban lasts, also when its hold is over', function (): void {
    protect($this->maru, HoldDelay::QuarterHour);
    $kill = killAgo(10, $this->vexPilot, $this->maruPilot);
    DB::table('bans')->insert(['user_id' => $this->vex->id, 'person' => 'x', 'player_id' => $this->vexPilot->id, 'began_at' => now()]);

    $this->travel(20)->minutes();
    expect(shownOf([$kill]))->toBe([]);
    DB::table('bans')->delete();
    expect(shownOf([$kill]))->toBe([0]);
});

/**
 * What the app of this pilot sends: a kill of Vex (101), Maru (102) or Nyx (103), seen by whoever reports it.
 *
 * @param  array{string, string}  $pilot  name and game number of who reports
 * @param  array{string, string}  $killer
 */
function appSends(User $user, array $pilot, array $killer, string $victim, string $vehicle, int $minutesAgo = 0): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('Test-PC', ['report-kills'])->plainTextToken)->postJson('/api/app/v1/kills', [
        'app_version' => '1.0.0', 'environment' => 'LIVE', 'pilot' => ['name' => $pilot[0], 'game_id' => $pilot[1]],
        'kills' => [[
            'key' => hash('sha256', "{$pilot[0]} {$vehicle}"), 'destroyed_at' => now()->subMinutes($minutesAgo)->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => $vehicle, 'vehicle_class' => 'RSI_Mantis', 'owner_id' => $victim, 'killer' => ['name' => $killer[0], 'game_id' => $killer[1]], 'reason' => 'Combat',
        ]],
    ])->assertOk();
}

const AS_VEX = ['Sample_Vex', '101'];
const AS_MARU = ['Test-Maru', '102'];

/** The site knows the numbers of these pilots, as it does once their apps have reported something. */
function knowsTheNumbers(): void
{
    foreach ([[test()->vexPilot, '101'], [test()->maruPilot, '102']] as [$pilot, $number]) {
        app(Pilots::class)->learn('LIVE', $number, $pilot, confirmed: true);
    }
}

/**
 * @return list<list<int>> the kills of every message that waits for Discord
 */
function newsFor(DiscordChannel $channel): array
{
    return Queue::pushed(PostKills::class, fn (PostKills $job): bool => $job->channelId === $channel->id)->map->killIds->all();
}

/** What the site does each minute. */
function theJobRuns(): void
{
    app()->call([new ReleaseHeldKills, 'handle']);
}

it('tells every app that a kill is held, and nothing else about it', function (User $protected): void {
    knowsTheNumbers();
    protect($protected);
    $held = ['key' => hash('sha256', 'Sample_Vex 1'), 'status' => 'held', 'kill_url' => null, 'message' => null];
    $nyx = User::factory()->create();

    appSends($this->vex, AS_VEX, AS_VEX, '102', '1')->assertExactJson(['results' => [$held]]);
    appSends($this->maru, AS_MARU, AS_VEX, '102', '1')->assertExactJson(['results' => [['key' => hash('sha256', 'Test-Maru 1')] + $held]]);
    appSends($nyx, ['Nyx', '103'], AS_VEX, '102', '1')->assertExactJson(['results' => [['key' => hash('sha256', 'Nyx 1')] + $held]]);
    // The app asks again.
    appSends($this->vex, AS_VEX, AS_VEX, '102', '1')->assertExactJson(['results' => [$held]]);

    $kill = Kill::query()->where('vehicle_id', '1')->sole();
    expect($kill->standing->value)->toBe('counted');

    $this->travel(30)->minutes();
    appSends($this->vex, AS_VEX, AS_VEX, '102', '1', minutesAgo: 30)->assertJsonPath('results.0.status', 'duplicate')->assertJsonPath('results.0.kill_url', route('kills.show', $kill));
    appSends($this->maru, AS_MARU, AS_VEX, '102', '1', minutesAgo: 30)->assertJsonPath('results.0.status', 'duplicate')->assertJsonPath('results.0.kill_url', route('kills.show', $kill));
})->with(['the killer is protected' => [fn (): User => test()->vex], 'the victim is protected' => [fn (): User => test()->maru]]);

it('answers as always when the report comes after the delay, and for kills of others', function (): void {
    knowsTheNumbers();
    protect($this->vex);

    appSends($this->vex, AS_VEX, AS_VEX, '102', '1', minutesAgo: 31)->assertJsonPath('results.0.status', 'recorded')->assertJsonPath('results.0.kill_url', fn (?string $url): bool => $url !== null);
    appSends($this->maru, AS_MARU, AS_MARU, '103', '2')->assertJsonPath('results.0.status', 'recorded')->assertJsonPath('results.0.kill_url', fn (?string $url): bool => $url !== null);
    // The reason why something is no kill is no secret.
    appSends($this->vex, AS_VEX, AS_VEX, '101', '3')->assertJsonPath('results.0.status', 'ignored')->assertJsonPath('results.0.message', fn (?string $why): bool => $why !== null);
});

it('posts a kill in Discord when it is no longer held, once', function (User $protected, int $delay): void {
    knowsTheNumbers();
    $channel = DiscordChannel::factory()->for($this->vex)->create();
    protect($protected, HoldDelay::from("{$delay}h"));

    // The victim's app is the first to tell of it. That is news for nobody's channel.
    appSends($this->maru, AS_MARU, AS_VEX, '102', '1');
    appSends($this->vex, AS_VEX, AS_VEX, '102', '1');
    appSends($this->vex, AS_VEX, AS_VEX, '102', '2', minutesAgo: 3);
    appSends($this->vex, AS_VEX, AS_VEX, '102', '1');
    $ids = Kill::query()->whereIn('vehicle_id', ['2', '1'])->orderBy('destroyed_at')->pluck('id')->all();

    $this->travel($delay * 60 - 4)->minutes();
    theJobRuns();
    expect(newsFor($channel))->toBe([]);

    $this->travel(4)->minutes();
    theJobRuns();
    theJobRuns();
    expect(newsFor($channel))->toBe([$ids])->and(HeldKill::query()->count())->toBe(0);
})->with(['the killer is protected' => [fn (): User => test()->vex], 'the victim is protected' => [fn (): User => test()->maru]])
    ->with(['a short delay' => [1], 'longer than a kill is news otherwise' => [24]]);

it('posts nothing that was no news when the site heard of it, and nothing of a banned pilot', function (): void {
    knowsTheNumbers();
    $channel = DiscordChannel::factory()->for($this->vex)->create();
    protect($this->maru, HoldDelay::ThreeHours);
    appSends($this->vex, AS_VEX, AS_VEX, '102', '1', minutesAgo: 90);
    $this->travel(3)->hours();
    theJobRuns();
    expect(newsFor($channel))->toBe([]);

    appSends($this->vex, AS_VEX, AS_VEX, '102', '2');
    app(Moderation::class)->ban($this->vex->fresh(), BanLength::Forever);
    $this->travel(4)->hours();
    theJobRuns();
    expect(Kill::query()->onTheBoard()->where('vehicle_id', '2')->exists())->toBeFalse();
});

it('takes young kills off the pages that are kept at once, and puts them back at once', function (): void {
    $board = app(Board::class);
    $kill = killAgo(10, $this->vexPilot, $this->maruPilot, ['system' => 'Pyro', 'place' => 'Ruin Station']);
    $seen = fn (): array => [
        count($board->feed('/kills')['data']), $board->pilotFacts($this->vexPilot)['tally']['kills']['total'], $board->pilotFacts($this->maruPilot)['tally']['losses']['total'],
        count($board->placeFeed('Pyro', 'Ruin Station', '/', null)['data']), str_contains((string) $this->get('/sitemap-places-1.xml')->getContent(), 'Pyro'),
    ];
    expect($seen())->toBe([5, 2, 2, 1, true]);

    app(Protections::class)->put($this->vex, HoldDelay::HalfHour, BanLength::OneMonth);
    expect($seen())->toBe([4, 1, 1, 0, false]);

    app(Protections::class)->end($this->vex);
    expect($seen())->toBe([5, 2, 2, 1, true])->and(HeldKill::query()->count())->toBe(0)->and($kill->fresh())->not->toBeNull();
});

it('refreshes the pages when a hold ends by itself', function (): void {
    $board = app(Board::class);
    killAgo(10, $this->vexPilot, $this->maruPilot);
    app(Protections::class)->put($this->vex, HoldDelay::HalfHour, BanLength::OneMonth);
    $this->travel(1195)->seconds();
    expect($board->pilotFacts($this->vexPilot)['tally']['kills']['total'])->toBe(1);
    $this->travel(5)->seconds();
    expect($board->pilotFacts($this->vexPilot)['tally']['kills']['total'])->toBe(1);

    theJobRuns();

    expect($board->pilotFacts($this->vexPilot)['tally']['kills']['total'])->toBe(2);
});

it('changes the delay and the end of a protection, and releases what is no longer held', function (): void {
    $kill = killAgo(20, $this->vexPilot, $this->maruPilot);
    $protections = app(Protections::class);
    $protections->put($this->vex, HoldDelay::OneHour, BanLength::OneDay);
    expect(shownOf([$kill]))->toBe([]);

    $protections->put($this->vex, HoldDelay::QuarterHour, BanLength::OneWeek);

    expect(shownOf([$kill]))->toBe([0])->and(HeldKill::query()->count())->toBe(0)
        ->and(Protection::query()->sole())->delay->toBe(HoldDelay::QuarterHour)->ends_at->toDateTimeString()->toBe('2026-03-17 12:00:00');
});

it('holds the kills of a pilot that the protected account gets later', function (): void {
    $this->nyxPilot->update(['user_id' => null]);
    $kill = killAgo(5, $this->nyxPilot, $this->maruPilot);
    app(Protections::class)->put($this->vex, HoldDelay::HalfHour, BanLength::OneMonth);
    expect(shownOf([$kill]))->toBe([0]);

    app(Pilots::class)->award($this->vex, 'Nyx');
    theJobRuns();

    expect(shownOf([$kill]))->toBe([])->and(HeldKill::query()->pluck('kill_id')->all())->toContain($kill->id);
});

it('leaves nothing behind when the account is deleted', function (bool $isBanned): void {
    knowsTheNumbers();
    app(Protections::class)->put($this->vex, HoldDelay::OneDay, BanLength::OneMonth);
    appSends($this->vex, AS_VEX, AS_VEX, '102', '1');

    if ($isBanned) {
        app(Moderation::class)->ban($this->vex->fresh(), BanLength::OneDay);
    }

    app(AccountRemoval::class)->remove($this->vex->fresh());
    theJobRuns();

    expect(Protection::query()->count())->toBe(0)->and(HeldKill::query()->count())->toBe(0)
        ->and(Kill::query()->onTheBoard()->where('vehicle_id', '1')->exists())->toBe(! $isBanned);
})->with(['an account like any other' => [false], 'a banned one' => [true]]);

it('looks every minute, and only while there is somebody to protect or something to release', function (): void {
    $task = collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event): bool => $event->description === ReleaseHeldKills::class);
    expect($task->expression)->toBe('* * * * *')->and($task->onOneServer)->toBeTrue()->and($task->filtersPass(app()))->toBeFalse();

    protect($this->vex, days: 1);
    expect($task->filtersPass(app()))->toBeTrue();

    // One that is over is forgotten.
    $this->travel(2)->days();
    theJobRuns();
    expect(Protection::query()->count())->toBe(0)->and($task->filtersPass(app()))->toBeFalse();
});

it('tells the protected player on their own page, and nobody else anywhere', function (): void {
    protect($this->vex, HoldDelay::OneHour, days: 7);

    $this->actingAs($this->vex)->withHeader('Accept-Language', 'de')->get('/account')->assertOk()->assertInertia(fn (Page $page) => $page
        ->where('protection.until', '2026-03-17T12:00:00.000000Z')
        ->where('protection.text', 'Deine Abschüsse und Verluste erscheinen später, für alle und auch in deiner App. Verzögerung: 1 Stunde. Das endet am {time}.'));
    $this->actingAs($this->maru)->get('/account')->assertInertia(fn (Page $page) => $page->where('protection', null));

    $this->travel(7)->days();
    $this->actingAs($this->vex)->get('/account')->assertInertia(fn (Page $page) => $page->where('protection', null));
});

it('says nothing in the texts every visitor gets', function (string $locale): void {
    expect(array_filter(array_keys(trans('site', locale: $locale)), fn (string $key): bool => preg_match('/protect|held|delay\.|stream/', $key) === 1))->toBe([]);
})->with(['en', 'de', 'es', 'fr', 'ko', 'ru', 'uk', 'zh-CN', 'zh-TW']);
