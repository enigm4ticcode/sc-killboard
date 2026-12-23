<?php

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Enums\ChannelPurpose;
use App\Http\Middleware\OnlyAdmins;
use App\Jobs\DeleteWebhook;
use App\Models\AuditEntry;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\User;
use App\Services\Discord\Channels;
use App\Services\Discord\Webhook;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;

require_once __DIR__.'/discord.php';

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
});

/**
 * Somebody presses the button on their account page.
 *
 * @return string the state in the address of Discord's page, which Discord hands back
 */
function goAndChoose(User $user, string $button = '/account/discord/choose'): string
{
    $address = test()->actingAs($user)->get($button)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

    return $query['state'];
}

/**
 * Discord sends them back after they have chosen a channel.
 */
function comeBack(string $state, string $answer = 'code=made-up-code'): TestResponse
{
    return test()->get("/sign-in/discord/callback?{$answer}&state={$state}");
}

function assertWebhookIsDeleted(string $id): void
{
    Queue::assertPushed(DeleteWebhook::class, fn (DeleteWebhook $job): bool => $job->id === $id);
}

it('sends a player to Discord\'s own page to choose a channel, and asks for nothing else there', function (): void {
    $address = $this->actingAs(User::factory()->create())->get('/account/discord/choose')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

    expect($address)->toStartWith('https://discord.com/oauth2/authorize?')
        ->and($query)->toHaveKeys(['state'])->toMatchArray([
            'response_type' => 'code',
            'client_id' => 'test-client',
            'scope' => 'webhook.incoming',
            'redirect_uri' => route('sign-in.callback'),
        ])
        ->and(strlen($query['state']))->toBeGreaterThanOrEqual(40)
        ->and($address)->not->toContain('test-secret');
});

it('has another state every time', function (): void {
    $user = User::factory()->create();

    expect(goAndChoose($user))->not->toBe(goAndChoose($user));
});

it('lets nobody choose who is not signed in, or is banned', function (): void {
    $this->get('/account/discord/choose')->assertRedirect(route('sign-in'));

    $banned = User::factory()->create();
    $banned->forceFill(['banned_at' => now()])->save();
    $this->actingAs($banned)->get('/account/discord/choose')->assertRedirect(route('account'))->assertSessionHas('error', 'banned');
});

it('adds the chosen channel, after a first message there', function (): void {
    fakeDiscord();
    Queue::fake();
    $user = User::factory()->create(['name' => MISCHIEVOUS_NAME]);

    comeBack(goAndChoose($user))->assertRedirect(route('account'))->assertSessionHas('status', 'discord.added');

    $channel = DiscordChannel::query()->sole();
    expect($channel)
        ->user_id->toBe($user->id)
        ->purpose->toBe(ChannelPurpose::Kills)
        ->is_ours->toBeTrue()
        ->failure->toBeNull()
        ->and($channel->webhook())->toEqual(new Webhook(CHOSEN_WEBHOOK['id'], CHOSEN_WEBHOOK['token']))
        ->and($channel->url())->toBe('https://discord.com/channels/400000000000000001/500000000000000001');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://discord.com/api/v10/oauth2/token'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-client:test-secret'))
        && $request->data() === ['grant_type' => 'authorization_code', 'code' => 'made-up-code', 'redirect_uri' => route('sign-in.callback')]);

    [$greeting] = messagesTo($channel);
    expectDiscordTakes($greeting);
    $text = textsIn($greeting)['0 description'];
    expect(asShown($text))->toContain(MISCHIEVOUS_NAME)
        ->and(markupIn($text))->toBe('')
        ->and(linksIn($text))->toBe(['SC Killboard' => 'http://localhost/'])
        ->and($greeting['allowed_mentions'])->toBe(['parse' => []]);

    expect(AuditEntry::query()->sole())->action->toBe(AuditAction::ChannelAdded)->account_id->toBe($user->id)->details->toBe(['purpose' => 'kills']);
    Queue::assertNotPushed(DeleteWebhook::class);
    $this->assertAuthenticatedAs($user);
});

it('greets in the language the player had when they chose, and remembers it', function (): void {
    fakeDiscord();
    $user = User::factory()->create();

    $this->withUnencryptedCookie('locale', 'uk');
    comeBack(goAndChoose($user))->assertSessionHas('status', 'discord.added');

    expect(DiscordChannel::query()->sole()->locale)->toBe('uk')
        ->and(textsIn(messagesTo()[0])['0 description'])->toMatch('/\p{Cyrillic}{3}/u');
});

it('takes no answer it did not ask for', function (Closure $state): void {
    fakeDiscord();
    $user = User::factory()->create();
    $made = $state($user);

    $this->actingAs($user);
    comeBack($made)->assertRedirect(route('account'))->assertSessionHas('error', 'sign_in.failed');

    Http::assertNothingSent();
    expect(DiscordChannel::query()->count())->toBe(0);
    $this->assertAuthenticatedAs($user);
})->with([
    'when nobody was asked' => [fn (): string => 'made-up'],
    'with another state' => [fn (User $user): string => substr(goAndChoose($user), 1).'x'],
    'with a state of somebody else' => [fn (): string => goAndChoose(User::factory()->create())],
]);

it('takes an answer once', function (): void {
    fakeDiscord();
    $user = User::factory()->create();
    $state = goAndChoose($user);

    comeBack($state)->assertSessionHas('status', 'discord.added');
    comeBack($state)->assertRedirect(route('account'))->assertSessionHas('error', 'sign_in.failed');

    expect(DiscordChannel::query()->count())->toBe(1);
    Http::assertSentCount(2);
});

it('changes nothing when somebody cancels on Discord', function (): void {
    fakeDiscord();
    $state = goAndChoose(User::factory()->create());

    comeBack($state, 'error=access_denied&error_description=The+resource+owner+denied')
        ->assertRedirect(route('account'))->assertSessionHas('status', 'discord.cancelled');

    Http::assertNothingSent();
    expect(DiscordChannel::query()->count())->toBe(0);
});

it('adds nothing when Discord does not hand over the channel', function (Closure $choice): void {
    fakeDiscord(choice: $choice);
    $state = goAndChoose(User::factory()->create());

    comeBack($state)->assertRedirect(route('account'))->assertSessionHas('error', 'discord.failed');

    expect(DiscordChannel::query()->count())->toBe(0)->and(messagesTo())->toBe([]);
})->with([
    'the code is refused' => [fn () => Http::response(['error' => 'invalid_grant'], 400)],
    'the site is not known' => [fn () => Http::response(['error' => 'invalid_client'], 401)],
    'trouble at Discord' => [fn () => Http::response('Bad gateway', 502)],
    'too many requests' => [fn () => Http::response(['message' => 'You are being rate limited.', 'retry_after' => 12.5], 429)],
    'no answer' => [fn () => Http::failedConnection()],
    'an answer without a webhook' => [fn () => Http::response(['access_token' => 'made-up'])],
    'a webhook that is none' => [fn () => Http::response(['webhook' => [...CHOSEN_WEBHOOK, 'id' => '../../users/@me']])],
    'a webhook without a token' => [fn () => Http::response(['webhook' => ['id' => CHOSEN_WEBHOOK['id']]])],
]);

it('adds nothing when Discord reports an error in place of a code', function (string $answer): void {
    fakeDiscord();
    $state = goAndChoose(User::factory()->create());

    comeBack($state, $answer)->assertRedirect(route('account'))->assertSessionHas('error', 'discord.failed');

    Http::assertNothingSent();
})->with(['an error' => 'error=server_error', 'nothing' => 'x=1', 'a list of codes' => 'code[]=a']);

it('gives a channel back that takes no messages', function (int $status, array $body): void {
    fakeDiscord(post: Http::response($body, $status));
    Queue::fake();
    $state = goAndChoose(User::factory()->create());

    comeBack($state)->assertRedirect(route('account'))->assertSessionHas('error', 'discord.failed');

    expect(DiscordChannel::query()->count())->toBe(0);
    assertWebhookIsDeleted(CHOSEN_WEBHOOK['id']);
})->with([
    'gone in between' => [404, ['message' => 'Unknown Webhook', 'code' => 10015]],
    'a forum' => [400, ['message' => 'Webhooks posted to forum channels must have a thread_name or thread_id', 'code' => 220001]],
    'not allowed' => [403, ['message' => 'Missing Permissions', 'code' => 50013]],
]);

it('keeps a channel when only the first message did not get through', function (): void {
    fakeDiscord(post: Http::response('Bad gateway', 502));
    Queue::fake();

    comeBack(goAndChoose(User::factory()->create()))->assertSessionHas('status', 'discord.added');

    expect(DiscordChannel::query()->sole()->failure)->toBeNull();
    Queue::assertNotPushed(DeleteWebhook::class);
});

it('does not post twice in a channel that is chosen twice', function (): void {
    fakeDiscord();
    Queue::fake();
    $user = User::factory()->create();
    $first = DiscordChannel::factory()->for($user)->create(['channel_id' => CHOSEN_WEBHOOK['channel_id']]);

    comeBack(goAndChoose($user))->assertRedirect(route('account'))->assertSessionHas('status', 'discord.already');

    expect(DiscordChannel::query()->sole()->id)->toBe($first->id)->and(messagesTo())->toBe([]);
    // The second webhook Discord has just made for the same channel.
    assertWebhookIsDeleted(CHOSEN_WEBHOOK['id']);
    Queue::assertPushed(DeleteWebhook::class, 1);
});

it('lets two players have their kills in the same channel', function (): void {
    fakeDiscord();
    DiscordChannel::factory()->create(['channel_id' => CHOSEN_WEBHOOK['channel_id']]);

    comeBack(goAndChoose(User::factory()->create()))->assertSessionHas('status', 'discord.added');

    expect(DiscordChannel::query()->count())->toBe(2);
});

it('puts a channel that had stopped working in order when it is chosen again', function (): void {
    fakeDiscord();
    Queue::fake();
    $user = User::factory()->create();
    // As many as are possible, and one of them has stopped: choosing it again makes them no more.
    DiscordChannel::factory()->for($user)->count(Channels::MOST - 1)->create();
    $stopped = DiscordChannel::factory()->for($user)->shared('Sample Wing')->create(['channel_id' => CHOSEN_WEBHOOK['channel_id'], 'failure' => 'gone']);
    ChannelGuest::factory()->for($stopped, 'channel')->create();

    comeBack(goAndChoose($user))->assertSessionHas('status', 'discord.mended');

    assertWebhookIsDeleted($stopped->webhook_id);
    Queue::assertPushed(DeleteWebhook::class, 1);
    // It keeps its name, its link and whoever has joined.
    expect($user->discordChannels()->count())->toBe(Channels::MOST)
        ->and($stopped->fresh())
        ->webhook_id->toBe(CHOSEN_WEBHOOK['id'])->token->toBe(CHOSEN_WEBHOOK['token'])->failure->toBeNull()
        ->name->toBe('Sample Wing')->invitation->toBe($stopped->invitation)
        ->and($stopped->guests()->count())->toBe(1);
});

it('ends an invitation to the same channel that stopped working when a player chooses it on their own', function (bool $hadIt, string $outcome): void {
    fakeDiscord();
    $user = User::factory()->create();
    DiscordChannel::factory()->for($user)->count($hadIt ? 1 : 0)->create(['channel_id' => CHOSEN_WEBHOOK['channel_id'], 'failure' => 'gone']);
    $stopped = DiscordChannel::factory()->shared()->create(['channel_id' => CHOSEN_WEBHOOK['channel_id'], 'failure' => 'gone']);
    [$visit, $elsewhere] = [ChannelGuest::factory()->for($user)->for($stopped, 'channel')->create(), ChannelGuest::factory()->for($user)->create()];

    comeBack(goAndChoose($user))->assertSessionHas('status', $outcome);

    $this->assertModelMissing($visit);
    $this->assertModelExists($elsewhere);
})->with(['for the first time' => [false, 'discord.added'], 'again, as theirs had stopped too' => [true, 'discord.mended']]);

it('has room for a few channels only', function (): void {
    fakeDiscord();
    Queue::fake();
    $user = User::factory()->create();
    DiscordChannel::factory()->for($user)->count(Channels::MOST - 1)->create();
    // On the way to Discord in one tab, while the last free place is taken in another.
    $state = goAndChoose($user);
    DiscordChannel::factory()->for($user)->create();

    comeBack($state)->assertRedirect(route('account'))->assertSessionHas('error', 'discord.too_many');
    $this->get('/account/discord/choose')->assertRedirect(route('account'))->assertSessionHas('error', 'discord.too_many');

    expect($user->discordChannels()->count())->toBe(Channels::MOST)->and(messagesTo())->toBe([]);
    assertWebhookIsDeleted(CHOSEN_WEBHOOK['id']);
});

it('gives a channel the name a player writes, on one line', function (string $written, ?string $kept): void {
    $channel = DiscordChannel::factory()->create();

    $this->actingAs($channel->user)->patch("/account/discord/{$channel->id}", ['name' => $written])
        ->assertRedirect(route('account'))->assertSessionHasNoErrors()->assertSessionHas('status', 'discord.named');

    expect($channel->fresh()->name)->toBe($kept);
    $this->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.channels.0.name', $kept));
})->with([
    'a name' => ['  Sample   Wing ', 'Sample Wing'],
    'the longest there can be' => [str_repeat('Ї', 40), str_repeat('Ї', 40)],
    'signs that turn a text around, and lines' => ["Sample\u{202E}\u{2066}\nWing\0", 'Sample Wing'],
    'nothing' => ['  ', null],
]);

it('refuses a name that is too long, none for a channel others know by it, one for somebody else\'s channel, and any from somebody who is banned', function (): void {
    $channel = DiscordChannel::factory()->create(['name' => 'Before']);
    $shared = DiscordChannel::factory()->for($channel->user)->shared('Shared')->create();
    $others = DiscordChannel::factory()->create(['name' => 'Not theirs']);

    $this->actingAs($channel->user);
    $this->patch("/account/discord/{$channel->id}", ['name' => str_repeat('x', 41)])->assertSessionHasErrors(['name' => 'That name is too long. Please make it shorter.']);
    $this->patch("/account/discord/{$channel->id}", ['name' => ['a list']])->assertSessionHasErrors('name');
    $this->patch("/account/discord/{$shared->id}", ['name' => ' '])->assertSessionHasErrors(['name' => 'Please enter a name.']);
    $this->patch("/account/discord/{$others->id}", ['name' => 'Taken over']);
    // Those who were invited would read what somebody who is banned writes.
    $channel->user->forceFill(['banned_at' => now()])->save();
    $this->patch("/account/discord/{$shared->id}", ['name' => 'An insult'])->assertSessionHas('error', 'banned');

    expect([$channel->fresh()->name, $shared->fresh()->name, $others->fresh()->name])->toBe(['Before', 'Shared', 'Not theirs']);
});

it('offers no channels while the sign-in with Discord is not set up', function (): void {
    config()->set('services.discord.client_secret', null);

    $this->actingAs(User::factory()->create())->get('/account/discord/choose')->assertRedirect(route('account'))->assertSessionHas('error', 'discord.failed');
    $this->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.isSetUp', false));
});

it('deletes the webhook in Discord when a player takes a channel back', function (): void {
    fakeDiscord();
    $user = User::factory()->create();
    [$channel, $stays] = DiscordChannel::factory()->for($user)->count(2)->create()->all();

    $this->actingAs($user)->delete("/account/discord/{$channel->id}")->assertRedirect(route('account'))->assertSessionHas('status', 'discord.removed');

    $this->assertModelMissing($channel);
    $this->assertModelExists($stays);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === $channel->webhook()->address());
    expect(AuditEntry::query()->sole())->action->toBe(AuditAction::ChannelRemoved)->account_id->toBe($user->id);

    // In a second tab, where it is still shown, and with a number that no channel can have.
    $this->delete("/account/discord/{$channel->id}")->assertRedirect(route('account'))->assertSessionHas('status', 'discord.removed');
    $this->delete('/account/discord/99999999999999999999')->assertRedirect(route('account'));
    Http::assertSentCount(1);
});

it('removes nobody else\'s channel', function (): void {
    Queue::fake();
    $others = DiscordChannel::factory()->create();
    $ofSite = DiscordChannel::factory()->ofSite(ChannelPurpose::Log)->create();

    $this->delete("/account/discord/{$others->id}")->assertRedirect(route('sign-in'));
    $this->actingAs(User::factory()->create());
    $this->delete("/account/discord/{$others->id}");
    $this->delete("/account/discord/{$ofSite->id}");

    $this->assertModelExists($others);
    $this->assertModelExists($ofSite);
    Queue::assertNothingPushed();
    expect(AuditEntry::query()->count())->toBe(0);
});

it('deletes the webhooks of somebody who deletes their account', function (): void {
    fakeDiscord();
    $user = User::factory()->create();
    [$first, $second] = DiscordChannel::factory()->for($user)->count(2)->create()->all();
    $others = DiscordChannel::factory()->create();

    $this->actingAs($user)->delete('/account')->assertRedirect(route('home'));

    expect(DiscordChannel::query()->pluck('id')->all())->toBe([$others->id])
        ->and(Http::recorded()->map(fn (array $pair): string => $pair[0]->method().' '.$pair[0]->url())->all())
        ->toEqualCanonicalizing(["DELETE {$first->webhook()->address()}", "DELETE {$second->webhook()->address()}"]);
});

it('adds no channel for somebody who has not agreed to the terms of use that came in the meantime', function (string $button, string $page): void {
    fakeDiscord();
    $user = User::factory()->admin()->create();
    $this->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
    $state = goAndChoose($user, $button);
    config()->set('killboard.terms_version', '2999-01-01');

    comeBack($state)->assertRedirect(route('agree'));

    expect(DiscordChannel::query()->count())->toBe(0);
    Http::assertNothingSent();
    $this->post('/agree', ['version' => '2999-01-01'])->assertRedirect(route($page));
})->with([['/account/discord/choose', 'account'], ['/admin/discord/log/choose', 'admin.discord']]);

it('gives the log to the channel an admin chooses, and takes it from the one before', function (): void {
    fakeDiscord();
    Queue::fake();
    $before = DiscordChannel::factory()->ofSite(ChannelPurpose::Log)->create();
    $forum = DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create();
    $admin = User::factory()->admin()->create();
    $this->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);

    comeBack(goAndChoose($admin, '/admin/discord/log/choose'))->assertRedirect(route('admin.discord'))->assertSessionHas('notice');

    $this->assertModelMissing($before);
    $this->assertModelExists($forum);
    expect(DiscordChannel::query()->where('purpose', ChannelPurpose::Log)->sole())->user_id->toBeNull()->webhook_id->toBe(CHOSEN_WEBHOOK['id'])
        ->and($admin->discordChannels()->count())->toBe(0)
        ->and(messagesTo())->toHaveCount(1);
    assertWebhookIsDeleted($before->webhook_id);
});

it('does not give the log to somebody who is no admin any more when they come back', function (?AdminRole $role): void {
    fakeDiscord();
    $admin = User::factory()->admin()->create();
    $this->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
    $state = goAndChoose($admin, '/admin/discord/log/choose');
    $admin->forceFill(['admin_role' => $role])->save();

    comeBack($state)->assertNotFound();

    Http::assertNothingSent();
    expect(DiscordChannel::query()->count())->toBe(0);
})->with(['nothing any more' => [null], 'a sub-admin' => [AdminRole::Sub]]);
