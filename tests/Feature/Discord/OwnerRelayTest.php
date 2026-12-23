<?php

use App\Enums\AuditAction;
use App\Enums\BanLength;
use App\Enums\ChannelPurpose;
use App\Jobs\RelayToOwner;
use App\Models\AuditEntry;
use App\Models\DiscordChannel;
use App\Models\Feedback;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Discord\Channels;
use App\Services\Discord\DiscordRefused;
use App\Services\Discord\OwnerRelay;
use App\Services\Discord\Webhook;
use App\Services\Kills\Moderation;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/discord.php';

beforeEach(fn () => $this->freezeSecond());

function logChannel(string $locale = 'en'): DiscordChannel
{
    return DiscordChannel::factory()->ofSite(ChannelPurpose::Log)->create(['locale' => $locale, 'last_entry_id' => (int) AuditEntry::query()->max('id')]);
}

/**
 * New accounts in the log, made a little while ago.
 *
 * @return list<int> the numbers of the accounts
 */
function newAccounts(int $count): array
{
    $accounts = range(1001, 1000 + $count);
    array_map(fn (int $account) => app(AuditLog::class)->record(AuditAction::AccountCreated, $account), $accounts);
    test()->travel(1)->minutes();

    return $accounts;
}

/**
 * The accounts in what was posted, line by line.
 *
 * @return list<int>
 */
function accountsIn(DiscordChannel $channel): array
{
    return collect(messagesTo($channel))
        ->flatMap(fn (array $message): array => explode("\n", $message['embeds'][0]['description']))
        ->map(fn (string $line): int => (int) basename(array_values(linksIn($line))[0]))->all();
}

it('posts the log in its order, several lines in a message, and every line once', function (): void {
    fakeDiscord();
    $channel = logChannel();
    $accounts = newAccounts(45);

    RelayToOwner::dispatchSync();
    RelayToOwner::dispatchSync();

    expect(accountsIn($channel))->toBe($accounts)
        ->and(count(messagesTo($channel)))->toBeLessThan(10)
        ->and(app(OwnerRelay::class)->hasWork())->toBeFalse();

    newAccounts(1);
    RelayToOwner::dispatchSync();
    expect(accountsIn($channel))->toBe([...$accounts, 1001]);
});

it('posts a very long log in several runs, and leaves nothing out', function (): void {
    fakeDiscord();
    $channel = logChannel();
    $accounts = newAccounts(250);

    RelayToOwner::dispatchSync();
    // Discord lets a webhook post only so much in a minute.
    expect(count(messagesTo($channel)))->toBeLessThanOrEqual(30)
        ->and(app(OwnerRelay::class)->hasWork())->toBeTrue();

    for ($run = 0; $run < 10 && app(OwnerRelay::class)->hasWork(); $run++) {
        RelayToOwner::dispatchSync();
    }

    expect(accountsIn($channel))->toBe($accounts);
});

it('says what happened, when and to which account, with a link and without the name of anybody', function (): void {
    fakeDiscord();
    $admin = User::factory()->admin()->create(['name' => '_Admin_']);
    $vex = User::factory()->create(['name' => 'Name_Of_Vex']);
    $channel = logChannel();
    $at = now()->getTimestamp();

    $this->actingAs($admin);
    app(Moderation::class)->ban($vex, BanLength::OneWeek);
    auth()->forgetGuards();
    app(Moderation::class)->unban($vex);
    app(AuditLog::class)->record(AuditAction::AppConnected, $vex->id);
    $this->travel(1)->minutes();
    RelayToOwner::dispatchSync();

    $account = "[account {$vex->id}](http://localhost/admin/accounts/{$vex->id})";
    [$message] = messagesTo($channel);
    expect(explode("\n", $message['embeds'][0]['description']))->toBe([
        "<t:{$at}:f> **Account banned \\(1 week\\)** {$account} by [account {$admin->id}](http://localhost/admin/accounts/{$admin->id})",
        "<t:{$at}:f> **Ban taken back** {$account} by a command",
        "<t:{$at}:f> **PC connected** {$account}",
    ])
        ->and(json_encode($message))->not->toContain('Name_Of_Vex')->not->toContain('_Admin_')
        ->and($message['allowed_mentions'])->toBe(['parse' => []]);
});

it('begins with what happens after the channel was chosen', function (): void {
    fakeDiscord();
    newAccounts(3);

    $channel = app(Channels::class)->add(null, ChannelPurpose::Log, new Webhook(CHOSEN_WEBHOOK['id'], CHOSEN_WEBHOOK['token']), CHOSEN_WEBHOOK, isOurs: true);
    [$after] = newAccounts(1);
    RelayToOwner::dispatchSync();

    [$message] = messagesTo($channel);
    [$first, $second] = explode("\n", $message['embeds'][0]['description']);
    expect($first)->toContain('Discord channel chosen for the log')
        ->and($second)->toContain("/admin/accounts/{$after})");
});

it('writes the log in the language of whoever chose the channel', function (): void {
    fakeDiscord();
    // A made-up language, so that the test needs to know no translation.
    trans()->addLines(['admin.did.account.created' => 'Xaccount', 'admin.log.account' => 'xnumber {number}'], 'xx');
    $channel = logChannel('xx');
    newAccounts(1);

    RelayToOwner::dispatchSync();

    expect(messagesTo($channel)[0]['embeds'][0]['description'])->toContain('**Xaccount** [xnumber 1001](');
});

it('fits the longest lines into what Discord takes, in every language', function (string $locale): void {
    fakeDiscord();
    config()->set('app.url', 'https://a-rather-long-address.example');
    $admin = User::factory()->admin()->create(['name' => str_repeat('_', 64)]);
    $channel = logChannel($locale);

    foreach (AuditAction::cases() as $action) {
        // Many of the same kind in a row, as when an admin cleans up.
        foreach (range(1, 20) as $number) {
            app(AuditLog::class)->record($action, 12345678, [
                'reports' => 123456, 'kills' => 123456, 'length' => BanLength::Forever->value, 'role' => 'sub', 'feedback' => 123456, 'purpose' => 'feedback',
            ], $admin->id);
        }
    }
    $this->travel(1)->minutes();

    for ($run = 0; $run < 20 && app(OwnerRelay::class)->hasWork(); $run++) {
        RelayToOwner::dispatchSync();
    }

    expect(accountsIn($channel))->toHaveCount(20 * count(AuditAction::cases()));
    array_map(expectDiscordTakes(...), messagesTo($channel));
})->with(['en', 'de', 'es', 'fr', 'ko', 'ru', 'uk', 'zh-CN', 'zh-TW']);

it('leaves an entry for the next run that may not be the only one of this moment', function (): void {
    fakeDiscord();
    $channel = logChannel();
    app(AuditLog::class)->record(AuditAction::AccountCreated, 1001);

    // Another request can hold a smaller number and store it a moment later. It would be left out for good.
    RelayToOwner::dispatchSync();
    expect(messagesTo())->toBe([]);

    $this->travel(1)->minutes();
    RelayToOwner::dispatchSync();
    expect(accountsIn($channel))->toBe([1001]);
});

it('goes on where it stopped when Discord goes away in the middle of the log', function (): void {
    fakeDiscord(post: Http::sequence()->push(['id' => '1'])->push('Bad gateway', 502)->whenEmpty(Http::response(['id' => '2'])));
    $channel = logChannel();
    $accounts = newAccounts(45);

    RelayToOwner::dispatchSync();
    expect(messagesTo())->toHaveCount(2);

    // Nothing is asked while Discord is left alone.
    RelayToOwner::dispatchSync();
    expect(messagesTo())->toHaveCount(2);

    $this->travel(2)->minutes();
    RelayToOwner::dispatchSync();

    $posted = accountsIn($channel);
    $refused = count(explode("\n", messagesTo($channel)[1]['embeds'][0]['description']));
    array_splice($posted, count(explode("\n", messagesTo($channel)[0]['embeds'][0]['description'])), $refused);
    expect($posted)->toBe($accounts);
});

it('asks no more for a channel that is gone, and still posts in the other', function (): void {
    $log = logChannel();
    $forum = DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create();
    Feedback::factory()->create();
    newAccounts(1);
    fakeDiscord(post: fn ($request) => str_contains($request->url(), $forum->webhook_id)
        ? Http::response(['message' => 'Unknown Webhook', 'code' => 10015], 404)
        : Http::response(['id' => '1']));

    RelayToOwner::dispatchSync();
    RelayToOwner::dispatchSync();

    expect(messagesTo($forum))->toHaveCount(1)
        ->and($forum->fresh()->failure)->toBe('gone')
        ->and(accountsIn($log))->toBe([1001])
        ->and(app(OwnerRelay::class)->hasWork())->toBeFalse();
});

it('says why Discord refuses the log, and keeps what was not posted', function (): void {
    Exceptions::fake();
    fakeDiscord(post: Http::sequence()->push(['message' => 'Missing Permissions', 'code' => 50013], 403)->whenEmpty(Http::response(['id' => '1'])));
    $channel = logChannel();
    newAccounts(2);

    RelayToOwner::dispatchSync();

    Exceptions::assertReported(DiscordRefused::class);
    expect($channel->fresh()->failure)->toContain('Missing Permissions');

    // An admin has put it in order.
    $channel->fresh()->update(['failure' => null]);
    RelayToOwner::dispatchSync();
    expect(accountsIn($channel))->toBe([1001, 1002, 1001, 1002]);
});

it('posts a feedback without its text when Discord does not take it, so that it holds up no other', function (): void {
    Exceptions::fake();
    fakeDiscord(post: fn (Request $request) => str_contains($request->body(), 'Harmful')
        ? Http::response(['message' => 'Message blocked by harmful links filter', 'code' => 240000], 400)
        : Http::response(['id' => '1', 'channel_id' => '700000000000000001']));
    $forum = DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create();
    $harmful = Feedback::factory()->create(['text' => 'Harmful words']);
    $next = Feedback::factory()->create(['text' => 'Good words']);

    RelayToOwner::dispatchSync();

    [$refused, $instead, $second] = messagesTo($forum);
    Exceptions::assertReported(DiscordRefused::class);
    expectDiscordTakes($instead);
    expect(json_encode($refused))->toContain('Harmful')
        ->and($instead['thread_name'])->toBe("Feedback {$harmful->id}")
        ->and(linksIn($instead['embeds'][0]['description']))->toBe(['Feedback' => 'http://localhost/admin/feedback'])
        ->and(json_encode($second))->toContain('Good words')
        ->and($harmful->fresh())->posted_at->not->toBeNull()->thread_id->toBe('700000000000000001')
        ->and($next->fresh()->posted_at)->not->toBeNull()
        ->and($forum->fresh()->failure)->toBeNull();
});

it('stops when a forum takes no feedback at all, and keeps them', function (int $code, string $failure, int $tries): void {
    Exceptions::fake();
    fakeDiscord(post: Http::response(['message' => 'No', 'code' => $code], 400));
    $forum = DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create();
    Feedback::factory()->count(2)->create();

    RelayToOwner::dispatchSync();

    expect(messagesTo($forum))->toHaveCount($tries)
        ->and($forum->fresh()->failure)->toContain($failure)
        ->and(Feedback::query()->whereNotNull('posted_at')->count())->toBe(0);
})->with([
    'it wants a tag' => [40067, 'needs_tag', 1],
    'it is no forum any more' => [220003, 'no_forum', 1],
    'it takes nothing, whatever is in it' => [50013, 'Discord answered 400 (code 50013)', 2],
]);

it('runs every minute, and only when something waits for a channel that works', function (): void {
    fakeDiscord();
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->description, 'RelayToOwner'));
    $isDue = fn (): bool => $event->filtersPass(app());

    newAccounts(1);
    Feedback::factory()->create();
    expect($event->expression)->toBe('* * * * *')->and($isDue())->toBeFalse();

    $log = logChannel();
    expect($isDue())->toBeFalse();
    newAccounts(1);
    expect($isDue())->toBeTrue();
    $log->update(['failure' => 'gone']);
    expect($isDue())->toBeFalse();

    DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create();
    expect($isDue())->toBeTrue();
    RelayToOwner::dispatchSync();
    expect($isDue())->toBeFalse();
});
