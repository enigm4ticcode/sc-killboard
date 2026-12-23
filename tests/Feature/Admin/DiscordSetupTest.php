<?php

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Enums\ChannelPurpose;
use App\Http\Middleware\OnlyAdmins;
use App\Jobs\DeleteWebhook;
use App\Jobs\RelayToOwner;
use App\Models\AuditEntry;
use App\Models\DiscordChannel;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;

/** Made up, in the form Discord gives them. */
const FORUM_WEBHOOK = '300000000000000001';
const FORUM_SECRET = 'made-up_secret-made-up_secret-made-up_secret-made-up_secret-made-up';
const FORUM_ADDRESS = 'https://discord.com/api/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET;

beforeEach(function (): void {
    Queue::fake();
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin)->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
});

/**
 * What Discord answers when the site looks at the webhook, and then when it posts there.
 *
 * @param  array<string, mixed>  $body
 */
function forumAnswers(int $status = 200, array $body = ['id' => '1', 'channel_id' => '600000000000000001'], int $look = 200): void
{
    Http::fake(['discord.com/api/v10/webhooks/*' => fn (Request $request) => $request->method() === 'GET'
        ? Http::response($look === 200 ? ['id' => FORUM_WEBHOOK, 'guild_id' => '400000000000000001', 'channel_id' => '500000000000000001'] : ['code' => 10015], $look)
        : Http::response($body, $status)]);
}

it('starts with no channel', function (): void {
    $this->get('/admin/discord')->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('admin/Discord', false)->where('canChoose', true)->where('feedback', null)->where('log', null));
});

it('saves the forum for feedback after a first thread is there', function (string $address): void {
    forumAnswers();

    $this->post('/admin/discord/feedback', ['address' => $address])
        ->assertRedirect(route('admin.discord'))->assertSessionHasNoErrors()
        ->assertSessionHas('notice', 'Feedback goes to that forum now. A first thread is there already.');

    // Always the site's own form of the address, whatever was pasted.
    Http::assertSentInOrder([
        fn (Request $request): bool => $request->method() === 'GET' && $request->url() === 'https://discord.com/api/v10/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET,
        fn (Request $request): bool => $request->method() === 'POST' && $request->url() === 'https://discord.com/api/v10/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET.'?wait=true'
            && $request['thread_name'] === 'Feedback from SC Killboard' && $request['allowed_mentions'] === ['parse' => []],
    ]);
    expect(DiscordChannel::query()->sole())
        ->user_id->toBeNull()->purpose->toBe(ChannelPurpose::Feedback)->webhook_id->toBe(FORUM_WEBHOOK)->token->toBe(FORUM_SECRET)
        ->is_ours->toBeFalse()->guild_id->toBe('400000000000000001')->channel_id->toBe('500000000000000001')->locale->toBe('en')->failure->toBeNull()
        ->and(DB::table('discord_channels')->value('token'))->not->toContain(FORUM_SECRET)
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::ChannelAdded)->actor_id->toBe($this->admin->id)->details->toBe(['purpose' => 'feedback']);
    // What waited for a forum follows at once.
    Queue::assertPushed(RelayToOwner::class, 1);
})->with([
    'as Discord copies it' => FORUM_ADDRESS,
    'with spaces around it' => '  '.FORUM_ADDRESS." \n",
    'of an older version' => 'https://discordapp.com/api/v9/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET,
    'of a test version' => 'https://canary.discord.com/api/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET.'/',
]);

it('never shows the address again', function (): void {
    DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create([
        'webhook_id' => FORUM_WEBHOOK, 'token' => FORUM_SECRET, 'guild_id' => '400000000000000001', 'channel_id' => '500000000000000001', 'is_ours' => false,
    ]);

    $answer = $this->get('/admin/discord')->assertOk()->assertInertia(fn (Page $page) => $page
        ->where('feedback', fn ($feedback): bool => collect($feedback)->except('since')->all() === ['url' => 'https://discord.com/channels/400000000000000001/500000000000000001', 'failure' => null, 'canStay' => false]));

    expect($answer->getContent())->not->toContain(FORUM_SECRET)->not->toContain(FORUM_WEBHOOK);
});

it('asks nobody about an address that is none of a webhook', function (mixed $address): void {
    $this->from('/admin/discord')->post('/admin/discord/feedback', $address === null ? [] : ['address' => $address])
        ->assertRedirect('/admin/discord')
        ->assertSessionHasErrors(['address' => 'That is not the address of a webhook. It starts with https://discord.com/api/webhooks/ and is copied with “Copy Webhook URL”.']);

    Http::assertNothingSent();
    expect(DiscordChannel::query()->count())->toBe(0);
})->with([
    'nothing' => null,
    'an empty one' => '',
    'a list' => [[FORUM_ADDRESS]],
    'another site' => 'https://example.com/api/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET,
    'a site with a similar name' => 'https://discord.com.example.com/api/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET,
    'one that is not encrypted' => 'http://discord.com/api/webhooks/'.FORUM_WEBHOOK.'/'.FORUM_SECRET,
    'a channel' => 'https://discord.com/channels/400000000000000001/500000000000000001',
    'without the secret' => 'https://discord.com/api/webhooks/'.FORUM_WEBHOOK,
    'with more behind it' => FORUM_ADDRESS.'/../../users',
]);

it('says what is wrong with a webhook, saves nothing, and keeps the address to itself', function (Closure $discord, string $why): void {
    $discord();
    $this->from('/admin/discord')->post('/admin/discord/feedback', ['address' => FORUM_ADDRESS])
        ->assertRedirect('/admin/discord')->assertSessionHasErrors(['address' => $why]);

    // Whoever has the address can post there, so it waits nowhere for the next page either.
    expect(json_encode(session()->all()))->not->toContain(FORUM_SECRET)
        ->and($this->get('/admin/discord')->getContent())->not->toContain(FORUM_SECRET)
        ->and(DiscordChannel::query()->count())->toBe(0)
        ->and(AuditEntry::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'one that was deleted' => [
        fn () => forumAnswers(look: 404),
        'Discord does not know this webhook. It may have been deleted: make a new one and copy its address again.',
    ],
    'a wrong secret' => [
        fn () => forumAnswers(look: 401),
        'Discord does not know this webhook. It may have been deleted: make a new one and copy its address again.',
    ],
    'a channel that is no forum' => [
        fn () => forumAnswers(400, ['code' => 220003, 'message' => 'Webhooks can only create threads in forum channels']),
        'That channel is not a forum, and only a forum can have a thread for each feedback. Make a channel of the type “Forum”, and the webhook in it.',
    ],
    'a forum that wants a tag' => [
        fn () => forumAnswers(400, ['code' => 40067, 'message' => 'A tag is required to create a forum post in this channel']),
        'That forum asks for a tag on every post, and the site cannot choose one. Open the settings of the channel and switch off “Require people to select tags when posting”.',
    ],
    'something else Discord does not like' => [
        fn () => forumAnswers(400, ['code' => 50035, 'message' => 'Invalid Form Body']),
        'Discord does not take messages there. It says: Discord answered 400 (code 50035): Invalid Form Body',
    ],
    'Discord in trouble' => [
        fn () => forumAnswers(look: 503),
        'Discord is not answering right now. Please try again in a few minutes.',
    ],
    'Discord away' => [
        fn () => Http::fake(['discord.com/*' => fn () => throw new ConnectionException('cURL error 28 for '.FORUM_ADDRESS)]),
        'Discord is not answering right now. Please try again in a few minutes.',
    ],
]);

it('takes no webhook that is in use for something else', function (?ChannelPurpose $purpose): void {
    $used = $purpose === null ? DiscordChannel::factory() : DiscordChannel::factory()->ofSite($purpose);
    $used->create(['webhook_id' => FORUM_WEBHOOK]);

    $this->post('/admin/discord/feedback', ['address' => FORUM_ADDRESS])
        ->assertSessionHasErrors(['address' => 'The site uses this webhook for something else already. Make a new one in the forum channel.']);

    Http::assertNothingSent();
    expect(DiscordChannel::query()->count())->toBe(1);
})->with(['the log' => [ChannelPurpose::Log], 'the kills of a player' => [null]]);

it('puts a new forum in the place of the old one, also when it is the same', function (string $old): void {
    DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create(['webhook_id' => $old, 'failure' => 'gone', 'is_ours' => false]);
    forumAnswers();

    $this->post('/admin/discord/feedback', ['address' => FORUM_ADDRESS])->assertSessionHasNoErrors();

    expect(DiscordChannel::query()->sole())->webhook_id->toBe(FORUM_WEBHOOK)->failure->toBeNull();
    Queue::assertNotPushed(DeleteWebhook::class);
})->with(['another one' => '300000000000000009', 'the same' => FORUM_WEBHOOK]);

it('posts a test, and uses a channel again that works after all', function (ChannelPurpose $purpose, ?string $thread): void {
    $channel = DiscordChannel::factory()->ofSite($purpose)->create(['failure' => 'gone']);
    Http::fake(["discord.com/api/v10/webhooks/{$channel->webhook_id}/*" => Http::response(['id' => '1'])]);

    $this->post("/admin/discord/{$purpose->value}/test")->assertRedirect(route('admin.discord'))
        ->assertSessionHas('notice', 'A test message is in the channel.')->assertSessionMissing('problem');

    Http::assertSent(fn (Request $request): bool => ($request->data()['thread_name'] ?? null) === $thread
        && $request['embeds'][0]['description'] === 'This is a test. Everything works.');
    Http::assertSentCount(1);
    expect($channel->fresh()->failure)->toBeNull();
})->with(['the forum' => [ChannelPurpose::Feedback, 'A test'], 'the log' => [ChannelPurpose::Log, null]]);

it('says beside the button when a test does not work, and why nothing is posted there', function (
    ChannelPurpose $purpose, int $status, array $body, string $problem, ?string $failure, ?string $shown, bool $canStay = false,
): void {
    $channel = DiscordChannel::factory()->ofSite($purpose)->create();
    Http::fake(['discord.com/*' => Http::response($body, $status)]);

    $this->post("/admin/discord/{$purpose->value}/test")->assertRedirect(route('admin.discord'))->assertSessionHas('problem', $problem)->assertSessionMissing('notice');

    expect($channel->fresh()->failure)->toBe($failure);
    $this->get('/admin/discord')->assertInertia(fn (Page $page) => $page->where('problem', $problem)->where('about', $purpose->value));
    $this->get('/admin/discord')->assertInertia(fn (Page $page) => $page->where('problem', null)->where('about', null)
        ->where("{$purpose->value}.failure", $shown)->where("{$purpose->value}.canStay", $canStay));
    $this->get('/admin')->assertInertia(fn (Page $page) => $page->where('missingChannels', $failure === null
        ? [$purpose === ChannelPurpose::Log ? 'feedback' : 'log'] : ['feedback', 'log']));
})->with([
    'the webhook is gone' => [
        ChannelPurpose::Log, 404, ['code' => 10015], 'The test did not arrive.',
        'gone', 'The webhook does not exist any more. Somebody deleted it, or the channel, in Discord.',
    ],
    'the channel takes no such message' => [
        ChannelPurpose::Log, 400, ['code' => 220001, 'message' => 'Webhooks posted to forum channels must have a thread_name or thread_id'],
        'The test did not arrive.',
        'Discord answered 400 (code 220001): Webhooks posted to forum channels must have a thread_name or thread_id',
        'Discord does not take messages there. It says: Discord answered 400 (code 220001): Webhooks posted to forum channels must have a thread_name or thread_id',
    ],
    'the channel is no forum any more' => [
        ChannelPurpose::Feedback, 400, ['code' => 220003, 'message' => 'Webhooks can only create threads in forum channels'], 'The test did not arrive.', 'no_forum',
        'That channel is not a forum, and only a forum can have a thread for each feedback. Make a channel of the type “Forum”, and the webhook in it.',
    ],
    // The webhook is still good, so the page asks for no other.
    'the forum wants a tag now' => [
        ChannelPurpose::Feedback, 400, ['code' => 40067, 'message' => 'A tag is required to create a forum post in this channel'], 'The test did not arrive.', 'needs_tag',
        'That forum asks for a tag on every post, and the site cannot choose one. Open the settings of the channel and switch off “Require people to select tags when posting”. Then press “Post a test” here.',
        true,
    ],
    // That passes, and the channel is as good as before.
    'Discord has trouble' => [ChannelPurpose::Log, 503, [], 'Discord is not answering right now. Please try again in a few minutes.', null, null],
]);

it('stops posting in a channel, and leaves a webhook alone that somebody made by hand', function (ChannelPurpose $purpose, bool $isOurs): void {
    $channel = DiscordChannel::factory()->ofSite($purpose)->create(['is_ours' => $isOurs]);
    $players = DiscordChannel::factory()->create();

    $this->delete("/admin/discord/{$purpose->value}")->assertRedirect(route('admin.discord'))->assertSessionHas('notice', 'Nothing is posted in that channel any more.');
    // A second press finds nothing, and the log says nothing of it.
    $this->delete("/admin/discord/{$purpose->value}")->assertRedirect(route('admin.discord'))->assertSessionHas('notice');

    expect(DiscordChannel::query()->pluck('id')->all())->toBe([$players->id])
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::ChannelRemoved)->account_id->toBeNull()->details->toBe(['purpose' => $purpose->value]);
    $isOurs
        ? Queue::assertPushed(DeleteWebhook::class, fn (DeleteWebhook $job): bool => $job->id === $channel->webhook_id)
        : Queue::assertNotPushed(DeleteWebhook::class);
})->with(['the forum' => [ChannelPurpose::Feedback, false], 'the log' => [ChannelPurpose::Log, true]]);

it('has no test and no removal for the channels of players, nor a test without a channel', function (): void {
    DiscordChannel::factory()->create();

    $this->post('/admin/discord/kills/test')->assertNotFound();
    $this->delete('/admin/discord/kills')->assertNotFound();
    $this->post('/admin/discord/log/test')->assertNotFound();
    $this->post('/admin/discord/feedback/test')->assertNotFound();

    expect(DiscordChannel::query()->count())->toBe(1);
});

/**
 * Presses "Choose a server and channel", and gives back what the site asks of Discord's page.
 *
 * @return array<string, string>
 */
function chooseLogChannel(): array
{
    $address = (string) test()->get('/admin/discord/log/choose')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($address, PHP_URL_QUERY), $asked);
    expect($address)->toStartWith('https://discord.com/oauth2/authorize?');

    return $asked;
}

it('gets the channel for the log from Discord\'s own page', function (): void {
    AuditEntry::query()->create(['action' => AuditAction::AccountCreated]);
    $before = AuditEntry::query()->sole()->id;
    Http::fake([
        'discord.com/api/v10/oauth2/token' => Http::response(['webhook' => [
            'id' => FORUM_WEBHOOK, 'token' => FORUM_SECRET, 'guild_id' => '400000000000000001', 'channel_id' => '500000000000000001',
        ]]),
        'discord.com/api/v10/webhooks/*' => Http::response(['id' => '1']),
    ]);
    $asked = chooseLogChannel();
    expect($asked)->scope->toBe('webhook.incoming')->redirect_uri->toEndWith('/sign-in/discord/callback');

    $this->get("/sign-in/discord/callback?code=x&state={$asked['state']}")->assertRedirect(route('admin.discord'))
        ->assertSessionHas('notice', 'The log goes to that channel now. A first message is there already.');

    // It starts with what happens from now on, this very choice being the first.
    expect(DiscordChannel::query()->sole())->purpose->toBe(ChannelPurpose::Log)->user_id->toBeNull()->is_ours->toBeTrue()->last_entry_id->toBe($before)
        ->and(AuditEntry::query()->latest('id')->first())->action->toBe(AuditAction::ChannelAdded)->account_id->toBeNull()->details->toBe(['purpose' => 'log']);
});

it('changes nothing when no channel is chosen in the end', function (string $answer, string $kind, string $says): void {
    $channel = DiscordChannel::factory()->ofSite(ChannelPurpose::Log)->create();
    Http::fake(['discord.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
    $state = chooseLogChannel()['state'];

    $this->get("/sign-in/discord/callback?{$answer}&state={$state}")->assertRedirect(route('admin.discord'))->assertSessionHas($kind, $says);

    expect(DiscordChannel::query()->sole()->id)->toBe($channel->id)->and(AuditEntry::query()->count())->toBe(0);
    $this->assertAuthenticatedAs($this->admin);
})->with([
    'cancelled' => ['error=access_denied', 'notice', 'You cancelled on Discord, so nothing has changed.'],
    'an answer that is no good' => ['code=x', 'problem', 'Discord did not hand over the channel. Please try again.'],
]);

it('takes the channel for the log from nobody who is no full admin any more', function (?AdminRole $role): void {
    $state = chooseLogChannel()['state'];
    $this->admin->forceFill(['admin_role' => $role])->save();

    $this->get("/sign-in/discord/callback?code=x&state={$state}")->assertNotFound();

    Http::assertNothingSent();
    expect(DiscordChannel::query()->count())->toBe(0);
})->with(['a player' => [null], 'a sub-admin' => [AdminRole::Sub]]);

it('cannot offer Discord\'s page where the sign-in is not set up', function (): void {
    config()->set('services.discord.client_secret', null);

    $this->get('/admin/discord')->assertInertia(fn (Page $page) => $page->where('canChoose', false));
    $this->get('/admin/discord/log/choose')->assertNotFound();
});

it('lists what people have sent, the newest first, with the thread it has in Discord', function (): void {
    $user = User::factory()->create(['name' => 'Vex']);
    DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create(['guild_id' => '400000000000000001']);
    $first = Feedback::factory()->for($user)->create(['text' => 'It does not work', 'posted_at' => now(), 'thread_id' => '600000000000000001']);
    Feedback::factory()->for($user)->count(20)->create();

    $this->get('/admin/feedback')->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('admin/Feedback', false)->where('hasChannel', true)->has('feedback', 20)
        ->where('feedback.0.isPosted', false)->where('feedback.0.threadUrl', null)
        ->where('older', '/admin/feedback?before='.($first->id + 1)));
    $this->get('/admin/feedback?before='.($first->id + 1))->assertInertia(fn (Page $page) => $page->where('older', null)->where('feedback', [[
        'id' => $first->id, 'kind' => 'bug', 'text' => 'It does not work', 'at' => $first->created_at->toJSON(), 'account' => $user->id, 'name' => 'Vex', 'page' => '/kills',
        'browser' => 'Test browser', 'appVersion' => '0.6.1', 'isPosted' => true, 'threadUrl' => 'https://discord.com/channels/400000000000000001/600000000000000001',
    ]]));
});
