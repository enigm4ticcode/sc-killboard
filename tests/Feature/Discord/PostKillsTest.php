<?php

use App\Enums\KillStanding;
use App\Jobs\PostKills;
use App\Models\DiscordChannel;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Models\User;
use App\Services\Discord\DiscordRefused;
use App\Services\Discord\KillMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/discord.php';

/*
| Vex shoots, Maru loses the ship, Orrin watches. Vex has chosen a channel in Discord for new kills.
*/
const SHOOTER = ['name' => 'Sample_Vex', 'game_id' => '101'];
const OWNER = ['name' => 'Test-Maru', 'game_id' => '102'];
const ONLOOKER = ['name' => 'Example_Orrin', 'game_id' => '103'];

beforeEach(function (): void {
    $this->withoutVite();
    $this->freezeSecond();
});

/**
 * An app sends what its pilot saw: Vex destroyed ships of Maru, one for each number.
 *
 * @param  array{name: string, game_id: string}  $pilot
 * @param  list<string>  $vehicles
 * @param  array<string, mixed>  $changes  to each kill
 */
function appSaw(User $user, array $pilot, array $vehicles, array $changes = []): TestResponse
{
    // A report also has pilots looked up at RSI, which is nothing for these tests.
    Queue::fakeExcept([PostKills::class]);
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('Test-PC', ['report-kills'])->plainTextToken)->postJson('/api/app/v1/kills', [
        'app_version' => '1.0.0',
        'environment' => 'LIVE',
        'pilot' => $pilot,
        'kills' => array_map(fn (string $vehicle): array => [
            'key' => hash('sha256', $vehicle),
            'destroyed_at' => now()->format('Y-m-d\TH:i:s.v\Z'),
            'vehicle_id' => $vehicle,
            'vehicle_class' => 'RSI_Mantis',
            'owner_id' => OWNER['game_id'],
            'killer' => SHOOTER,
            'reason' => 'Combat',
            ...$changes,
        ], $vehicles),
    ])->assertOk();
}

function channelOf(User $user, string $locale = 'en'): DiscordChannel
{
    return DiscordChannel::factory()->for($user)->create(['locale' => $locale]);
}

/**
 * The kills in a message, by the number at the end of their address.
 *
 * @param  list<array<string, mixed>>  $messages
 * @return list<int>
 */
function killsIn(array $messages): array
{
    return collect($messages)->flatMap(fn (array $message): array => array_column($message['embeds'], 'url'))
        ->map(fn (string $address): int => (int) basename($address))->all();
}

it('posts a new kill in every channel its pilot has chosen, and in nobody else\'s', function (): void {
    fakeDiscord();
    $vex = User::factory()->create();
    [$first, $second] = [channelOf($vex), channelOf($vex)];
    $stopped = DiscordChannel::factory()->for($vex)->create(['failure' => 'gone']);
    $others = channelOf(User::factory()->create());

    appSaw($vex, SHOOTER, ['1'])->assertJsonPath('results.0.status', 'recorded');

    $kill = Kill::query()->sole();
    expect(killsIn(messagesTo($first)))->toBe([$kill->id])
        ->and(killsIn(messagesTo($second)))->toBe([$kill->id])
        ->and(messagesTo($stopped))->toBe([])
        ->and(messagesTo($others))->toBe([]);
});

it('posts only what the killer\'s own app says', function (): void {
    fakeDiscord();
    [$vex, $maru, $orrin] = User::factory()->count(3)->create()->all();
    $channel = channelOf($vex);
    channelOf($maru);
    channelOf($orrin);

    appSaw($maru, OWNER, ['1']);
    appSaw($orrin, ONLOOKER, ['1', '2']);
    expect(messagesTo())->toBe([]);

    appSaw($vex, SHOOTER, ['1'])->assertJsonPath('results.0.status', 'confirmed');
    expect(messagesTo())->toHaveCount(1)
        ->and(killsIn(messagesTo($channel)))->toBe([Kill::query()->where('vehicle_id', '1')->sole()->id]);
});

it('goes by whose kill it is on the board when somebody else was named for it before', function (bool $isVerified): void {
    fakeDiscord();
    [$vex, $orrin] = User::factory()->count(2)->create()->all();
    channelOf($vex);
    Player::factory()->for($vex)->create(['name' => 'Sample_Vex', 'verified_at' => $isVerified ? now() : null]);

    appSaw($orrin, ONLOOKER, ['1'], ['killer' => ['name' => 'Somebody_Else', 'game_id' => '104']]);
    appSaw($vex, SHOOTER, ['1']);

    expect(Kill::query()->sole()->killer->name)->toBe($isVerified ? 'Sample_Vex' : 'Somebody_Else')
        ->and(messagesTo())->toHaveCount($isVerified ? 1 : 0);
})->with(['the board believes the pilot' => true, 'the board does not' => false]);

it('posts a kill once, however often it is reported', function (): void {
    fakeDiscord();
    $vex = User::factory()->create();
    channelOf($vex);

    appSaw($vex, SHOOTER, ['1']);
    appSaw($vex, SHOOTER, ['1'])->assertJsonPath('results.0.status', 'duplicate');
    // The same ship again, as an app reports it that has forgotten what it sent.
    appSaw($vex, SHOOTER, ['1'], ['key' => hash('sha256', 'another key')])->assertJsonPath('results.0.status', 'duplicate');
    appSaw(User::factory()->create(), OWNER, ['1'])->assertJsonPath('results.0.status', 'confirmed');

    expect(messagesTo())->toHaveCount(1);
});

it('does not post the old kills of an app that was offline', function (): void {
    fakeDiscord();
    $vex = User::factory()->create();
    channelOf($vex);

    appSaw($vex, SHOOTER, ['1'], ['destroyed_at' => now()->subDay()->format('Y-m-d\TH:i:s.v\Z')])->assertJsonPath('results.0.status', 'recorded');

    expect(messagesTo())->toBe([]);
});

it('does not post a ship that is not on the board', function (array $changes): void {
    fakeDiscord();
    $vex = User::factory()->create();
    channelOf($vex);

    appSaw($vex, SHOOTER, ['1'], $changes)->assertJsonPath('results.0.status', 'ignored');

    expect(messagesTo())->toBe([]);
})->with([
    'blown up from its own controls' => [['at_controls' => true]],
    'destroyed by its owner' => [['owner_id' => SHOOTER['game_id']]],
    'removed by the game' => [['reason' => 'GameRules']],
]);

it('leaves out kills that went off the board while the message waited', function (): void {
    fakeDiscord();
    $channel = DiscordChannel::factory()->create();
    [$gone, $offTheBoard, $stays] = [Kill::factory()->create(), Kill::factory()->atControls()->create(), Kill::factory()->create()];
    $gone->delete();

    PostKills::dispatch($channel->id, [$gone->id, $offTheBoard->id]);
    expect(messagesTo())->toBe([]);

    PostKills::dispatch($channel->id, [$gone->id, $offTheBoard->id, $stays->id]);
    expect(killsIn(messagesTo()))->toBe([$stays->id]);
});

it('posts nothing for a channel that was taken back while the message waited', function (): void {
    fakeDiscord();
    $channel = DiscordChannel::factory()->create();
    $kill = Kill::factory()->create();
    $channel->delete();

    PostKills::dispatch($channel->id, [$kill->id]);

    expect(messagesTo())->toBe([]);
});

it('posts a suspicious kill like any other, with nothing that marks it', function (KillStanding $standing, ?KillStanding $suspicion): void {
    fakeDiscord();
    $channel = DiscordChannel::factory()->create();
    $kill = Kill::factory()->unconfirmed()->create();

    PostKills::dispatch($channel->id, [$kill->id]);
    $kill->update(['standing' => $standing, 'suspicion' => $suspicion]);
    PostKills::dispatch($channel->id, [$kill->id]);

    [$ordinary, $suspicious] = messagesTo($channel);
    expect($kill->fresh()->isSuspicious())->toBeTrue()
        ->and($suspicious)->toBe($ordinary);
})->with([
    'confirmed' => [KillStanding::TooMany, null],
    'confirmed, for another reason' => [KillStanding::SameVictim, null],
    'unconfirmed' => [KillStanding::Unconfirmed, KillStanding::TooMany],
]);

it('announces a kill that is suspicious from the start', function (): void {
    fakeDiscord();
    config()->set('killboard.counting.most_in_a_day', 1);
    $vex = User::factory()->create();
    channelOf($vex);

    foreach (['1', '2', '3'] as $vehicle) {
        appSaw($vex, SHOOTER, [$vehicle], ['owner_id' => "20{$vehicle}"]);
    }

    expect(Kill::query()->suspicious()->count())->toBeGreaterThan(0)
        ->and(killsIn(messagesTo()))->toBe(Kill::query()->orderBy('id')->pluck('id')->all());
});

it('splits many kills into messages, the oldest first', function (): void {
    fakeDiscord();
    $vex = User::factory()->create();
    $channel = channelOf($vex);

    appSaw($vex, SHOOTER, ['1', '2', '3', '4', '5', '6', '7']);

    expect(killsIn(messagesTo($channel)))->toBe(Kill::query()->orderBy('id')->pluck('id')->all())->toHaveCount(7);
    array_map(expectDiscordTakes(...), messagesTo($channel));
});

it('is a card with links to the kill, both ships, the place, and both pilots and organizations here and at RSI', function (string $place): void {
    fakeDiscord();
    $kill = Kill::factory()->create([
        'killer_id' => Player::factory()->for(Organization::factory()->create(['spectrum_id' => 'TESTORG', 'name' => 'Test & Company']))->create(['name' => 'Sample_Vex'])->id,
        'victim_id' => Player::factory()->for(Organization::factory()->create(['spectrum_id' => 'OTHERS', 'name' => 'The (Others)']))->create(['name' => '_Test-Maru_'])->id,
        'ship_id' => Ship::factory()->create(['name' => 'Mantis', 'class_name' => 'RSI_Mantis', 'image_hash' => str_repeat('a', 32)])->id,
        'killer_ship_id' => Ship::factory()->create(['name' => 'Ares Star Fighter *Ion*', 'class_name' => 'CRUS_Starfighter_Ion'])->id,
        'system' => 'Stanton',
        'place' => $place,
    ]);

    PostKills::dispatch(DiscordChannel::factory()->create()->id, [$kill->id]);

    [$message] = messagesTo();
    [$embed] = $message['embeds'];
    $texts = textsIn($message);
    $links = linksIn(implode("\n", $texts));
    unset($links['RSI']);

    expect($texts['0 Killer'])->toBe(implode("\n", [
        '**[Sample\_Vex](http://localhost/players/Sample_Vex)** ([RSI](https://robertsspaceindustries.com/en/citizens/Sample_Vex))',
        '[Ares Star Fighter \*Ion\*](http://localhost/ships/CRUS_Starfighter_Ion)',
        '[Test & Company](http://localhost/organizations/TESTORG) ([RSI](https://robertsspaceindustries.com/en/orgs/TESTORG))',
    ]))->and($texts['0 Victim'])->toBe(implode("\n", [
        '**[\_Test-Maru\_](http://localhost/players/_Test-Maru_)** ([RSI](https://robertsspaceindustries.com/en/citizens/_Test-Maru_))',
        '[Mantis](http://localhost/ships/RSI_Mantis)',
        '[The \(Others\)](http://localhost/organizations/OTHERS) ([RSI](https://robertsspaceindustries.com/en/orgs/OTHERS))',
    ]))->and(array_column($embed['fields'], 'inline'))->toBe([true, true])
        ->and(array_keys(linksIn($texts['0 description'])))->toBe([$place, 'Stanton'])
        ->and($texts['0 description'])->toEndWith("\n<t:{$kill->destroyed_at->getTimestamp()}:f>")
        ->and($embed['url'])->toBe("http://localhost/kills/{$kill->id}")
        ->and(asShown($embed['title']))->toBe('Sample_Vex destroyed _Test-Maru_’s Mantis')
        ->and($embed['thumbnail']['url'])->toBe(route('ship-images.show', str_repeat('a', 32).'-large.webp'))
        ->and(public_path((string) parse_url($message['avatar_url'], PHP_URL_PATH)))->toBeFile();

    foreach ([$embed['url'], ...$links] as $address) {
        $this->get($address)->assertOk();
    }
})->with(['Daymar', 'Pad #4 (old) & more?', 'Поселення Ї']);

it('says what is not known instead of leaving it out', function (array $kill, string $where): void {
    fakeDiscord();
    $kill = Kill::factory()->create(['victim_id' => null, 'killer_ship_id' => null, ...$kill]);

    PostKills::dispatch(DiscordChannel::factory()->create()->id, [$kill->id]);

    [$message] = messagesTo();
    expectDiscordTakes($message);
    expect($message['embeds'][0]['title'])->toEndWith("destroyed an unknown pilot’s {$kill->ship->name}")
        ->and(textsIn($message)['0 Victim'])->toStartWith("**Unknown pilot**\n[")->not->toContain('RSI')
        ->and(textsIn($message)['0 description'])->toBe("{$where}\n<t:{$kill->destroyed_at->getTimestamp()}:f>");
})->with([
    'nothing of the place' => [['system' => null, 'place' => null], 'Place unknown'],
    'only the system' => [['place' => null], 'Somewhere in [Stanton](http://localhost/systems/Stanton)'],
    'only the place' => [['system' => null, 'place' => 'Deep_Space'], 'Near Deep\_Space'],
]);

it('says when a kill happened on a test server', function (): void {
    fakeDiscord();
    $channel = DiscordChannel::factory()->create();

    PostKills::dispatch($channel->id, [Kill::factory()->testServer()->create()->id]);
    PostKills::dispatch($channel->id, [Kill::factory()->create()->id]);

    [$onTest, $onLive] = messagesTo();
    expect($onTest['embeds'][0]['footer']['text'])->toBe('Test server (PTU)')
        ->and($onLive['embeds'][0])->not->toHaveKey('footer');
});

it('writes in the language of the channel, whatever the app speaks', function (): void {
    fakeDiscord();
    $vex = User::factory()->create();
    [$german, $russian] = [channelOf($vex, 'de'), channelOf($vex, 'ru')];

    $this->withHeader('Accept-Language', 'fr');
    appSaw($vex, SHOOTER, ['1']);

    $namesIn = fn (DiscordChannel $channel): array => array_column(messagesTo($channel)[0]['embeds'][0]['fields'], 'name');
    expect($namesIn($german))->toBe(['Täter', 'Opfer'])
        ->and($namesIn($russian))->toBe(['Убийца', 'Жертва'])
        ->and(messagesTo($german)[0]['embeds'][0]['title'])->toEndWith('von Unbekannt zerstört');
});

it('makes names harmless that hold markup, addresses or mentions', function (): void {
    fakeDiscord();
    $organization = Organization::factory()->create(['name' => mb_substr(MISCHIEVOUS_NAME, 0, 55)]);
    $kill = Kill::factory()->create([
        'killer_id' => Player::factory()->for($organization)->create(['name' => '__Vex__'])->id,
        'ship_id' => Ship::factory()->create(['name' => '`Mantis` ||x||'])->id,
        'system' => null,
        'place' => '[Daymar](https://evil.example)',
    ]);

    PostKills::dispatch(DiscordChannel::factory()->create()->id, [$kill->id]);

    [$message] = messagesTo();
    $texts = textsIn($message);

    expect($message['allowed_mentions'])->toBe(['parse' => []])
        // What is left is the card's own: a pilot in bold on each side, and the time.
        ->and(array_map(markupIn(...), $texts))->toBe(['0 title' => '', '0 description' => '<>', '0 Killer' => '****', '0 Victim' => '****'])
        ->and(array_keys(linksIn($texts['0 Killer'])))->toBe(['__Vex__', 'RSI', mb_substr(MISCHIEVOUS_NAME, 0, 55)])
        ->and(asShown($texts['0 description']))->toStartWith("Near [Daymar](https://evil.example)\n");

    foreach (linksIn(implode("\n", $texts)) as $address) {
        expect($address)->toMatch('~^(http://localhost/|https://robertsspaceindustries\.com/en/(citizens|orgs)/)~');
    }
});

it('stays within what Discord takes in a message with the longest names there can be', function (string $place): void {
    fakeDiscord();
    config()->set('app.url', 'https://a-rather-long-address.example');
    $channel = DiscordChannel::factory()->create();
    $pilot = fn (string $start): int => Player::factory()
        ->for(Organization::factory()->create(['spectrum_id' => str_pad($start, 10, 'X'), 'name' => str_repeat('[', 128)]))
        ->create(['name' => str_pad($start, 60, '_')])->id;
    $ship = fn (string $start): int => Ship::factory()->create(['name' => str_pad($start, 96, '*'), 'class_name' => str_pad($start, 96, '_')])->id;
    $kills = array_map(fn (int $number): int => Kill::factory()->testServer()->create([
        'killer_id' => $pilot("K{$number}"), 'victim_id' => $pilot("V{$number}"), 'ship_id' => $ship("S{$number}"), 'killer_ship_id' => $ship("F{$number}"), 'place' => $place,
    ])->id, range(1, KillMessage::MOST));

    foreach (array_keys(config('killboard.locales')) as $locale) {
        $channel->update(['locale' => $locale]);
        PostKills::dispatch($channel->id, $kills);
    }

    expect(messagesTo())->toHaveCount(count(config('killboard.locales')));
    array_map(expectDiscordTakes(...), messagesTo());
})->with(['signs' => [str_repeat('(', 60)], 'letters that are long in an address' => [str_repeat('站', 60)]]);

it('stops posting in a channel that is gone, and says so on the account page', function (int $status): void {
    $vex = User::factory()->create();
    [$gone, $works] = [channelOf($vex), channelOf($vex)];
    fakeDiscord(post: fn ($request) => str_contains($request->url(), $gone->webhook_id)
        ? Http::response(['message' => 'Unknown Webhook', 'code' => 10015], $status)
        : Http::response(['id' => '1']));

    appSaw($vex, SHOOTER, ['1']);
    appSaw($vex, SHOOTER, ['2']);

    expect(messagesTo($gone))->toHaveCount(1)
        ->and(messagesTo($works))->toHaveCount(2)
        ->and($gone->fresh()->failure)->not->toBeNull();
    $this->actingAs($vex)->get('/account')->assertInertia(fn ($page) => $page
        ->where('discord.channels.0.works', false)->where('discord.channels.1.works', true));
})->with(['not found' => 404, 'no longer allowed' => 401]);

it('reports a message Discord refuses, does not send it again, and goes on with the next', function (): void {
    Exceptions::fake();
    $vex = User::factory()->create();
    $channel = channelOf($vex);
    fakeDiscord(post: Http::sequence()->push(['message' => 'Invalid Form Body', 'code' => 50035], 400)->push(['id' => '1']));

    appSaw($vex, SHOOTER, ['1'])->assertJsonPath('results.0.status', 'recorded');
    appSaw($vex, SHOOTER, ['2']);

    Exceptions::assertReported(fn (DiscordRefused $exception): bool => $exception->reason === 50035);
    expect(messagesTo($channel))->toHaveCount(2)
        ->and($channel->fresh()->failure)->toBeNull();
});

it('waits as long as Discord asks for a channel, and goes on with the others', function (): void {
    [$busy, $free] = DiscordChannel::factory()->count(2)->create()->all();
    $kill = Kill::factory()->create();
    fakeDiscord(post: fn ($request) => str_contains($request->url(), $busy->webhook_id)
        ? Http::response(['message' => 'You are being rate limited.', 'retry_after' => 41.3, 'global' => false], 429)
        : Http::response(['id' => '1']));

    $job = (new PostKills($busy->id, [$kill->id]))->withFakeQueueInteractions();
    app()->call($job->handle(...));
    PostKills::dispatch($free->id, [$kill->id]);

    $job->assertReleased();
    expect($job->job->releaseDelay)->toBeBetween(42, 47)
        ->and($busy->fresh()->failure)->toBeNull()
        ->and(messagesTo($free))->toHaveCount(1);
});

it('keeps trying while Discord is away, and posts once when it is back', function (): void {
    config()->set('queue.default', 'database');
    $isAway = true;
    fakeDiscord(post: function () use (&$isAway) {
        return $isAway ? Http::response('Bad gateway', 502) : Http::response(['id' => '1']);
    });
    $kill = Kill::factory()->create();
    PostKills::dispatch(DiscordChannel::factory()->create()->id, [$kill->id]);
    // As the queue of the live site is worked on (docker/supervisord.conf).
    $work = fn () => $this->artisan('queue:work', ['--once' => true, '--queue' => 'default,discord,profiles', '--tries' => 3, '--sleep' => 0])->run();

    foreach (range(1, 6) as $attempt) {
        $work();
        $this->travel(2)->minutes();
    }

    expect(messagesTo())->toHaveCount(6);
    $isAway = false;
    $work();
    $work();

    expect(messagesTo())->toHaveCount(7)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('gives up a kill that is no news any more when Discord is back', function (): void {
    config()->set('queue.default', 'database');
    fakeDiscord(post: Http::response('Bad gateway', 502));
    PostKills::dispatch(DiscordChannel::factory()->create()->id, [Kill::factory()->create()->id]);

    $this->travel(1)->day();
    $this->artisan('queue:work', ['--once' => true, '--queue' => 'discord', '--tries' => 3, '--sleep' => 0])->run();

    expect(messagesTo())->toBe([])->and(DB::table('jobs')->count())->toBe(0);
});

it('records the kill and answers the app when the channels cannot be served', function (): void {
    fakeDiscord(post: Http::failedConnection());
    $vex = User::factory()->create();
    channelOf($vex);

    appSaw($vex, SHOOTER, ['1'])->assertJsonPath('results.0.status', 'recorded');

    expect(Kill::query()->count())->toBe(1);
});
