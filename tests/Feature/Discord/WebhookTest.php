<?php

use App\Enums\ChannelPurpose;
use App\Http\Middleware\OnlyAdmins;
use App\Jobs\DeleteWebhook;
use App\Jobs\PostKills;
use App\Jobs\RelayToOwner;
use App\Models\DiscordChannel;
use App\Models\Feedback;
use App\Models\Kill;
use App\Models\User;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordUnavailable;
use App\Services\Discord\Webhook;
use App\Services\Discord\WebhookGone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/discord.php';

const A_MESSAGE = ['embeds' => [['description' => 'Made-up text']]];

function chosenWebhook(): Webhook
{
    return new Webhook(CHOSEN_WEBHOOK['id'], CHOSEN_WEBHOOK['token']);
}

/**
 * The queue of the live site takes one job (docker/supervisord.conf).
 */
function workOffOneJob(): void
{
    test()->artisan('queue:work', ['--once' => true, '--queue' => 'default,discord,profiles', '--tries' => 3, '--sleep' => 0])->run();
}

it('stores the secret of a webhook encrypted', function (): void {
    $channel = DiscordChannel::factory()->create(['token' => CHOSEN_WEBHOOK['token']]);

    $stored = DB::table('discord_channels')->sole();

    expect(json_encode($stored))->not->toContain(CHOSEN_WEBHOOK['token'])
        ->and(Crypt::decryptString($stored->token))->toBe(CHOSEN_WEBHOOK['token'])
        ->and($channel->fresh()->webhook()->token)->toBe(CHOSEN_WEBHOOK['token'])
        ->and($channel->fresh()->toJson())->not->toContain(CHOSEN_WEBHOOK['token']);
});

it('shows neither the secret nor the number of a webhook on a page', function (?string $failure): void {
    $this->withoutVite();
    $admin = User::factory()->admin()->create();
    DiscordChannel::factory()->for($admin)->create(['webhook_id' => '300000000000000001', 'token' => 'secret-of-the-kills-'.str_repeat('a', 48), 'failure' => $failure]);
    DiscordChannel::factory()->ofSite(ChannelPurpose::Log)->create(['webhook_id' => '300000000000000002', 'token' => 'secret-of-the-log-'.str_repeat('b', 50), 'failure' => $failure]);
    DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create(['webhook_id' => '300000000000000003', 'token' => 'secret-of-the-forum-'.str_repeat('c', 48), 'failure' => $failure]);
    Feedback::factory()->create(['posted_at' => now(), 'thread_id' => '700000000000000001']);
    $this->actingAs($admin)->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);

    foreach (['/account', '/feedback', '/admin', "/admin/accounts/{$admin->id}", '/admin/discord', '/admin/feedback', '/admin/log'] as $page) {
        $this->get($page)->assertOk()->assertDontSee('secret-of-the', false)->assertDontSee('30000000000000000', false);
    }
})->with(['while it works' => [null], 'when it has stopped' => ['gone']]);

it('writes no secret to the log, whatever goes wrong', function (Closure $trouble): void {
    $this->withoutVite();
    $lines = [];
    // With the exceptions as text: that is how they get into the log.
    Event::listen(function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.' '.implode(' ', array_map(fn (mixed $value): string => is_scalar($value) || $value instanceof Stringable ? (string) $value : json_encode($value), $line->context));
    });
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'made-up-secret_of-the-site');
    $user = User::factory()->create();
    $channel = DiscordChannel::factory()->for($user)->create(['token' => CHOSEN_WEBHOOK['token']]);
    DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create(['token' => CHOSEN_WEBHOOK['token']]);
    Feedback::factory()->create();

    $asked = 0;
    $answer = function (Request $request) use (&$asked, $trouble) {
        $asked++;

        return $trouble($request);
    };
    fakeDiscord(post: $answer, delete: $answer);
    PostKills::dispatch($channel->id, [Kill::factory()->create()->id]);
    $this->travel(2)->minutes();
    RelayToOwner::dispatchSync();
    $this->travel(2)->minutes();
    $this->actingAs($user)->delete("/account/discord/{$channel->id}");
    $this->travel(2)->minutes();
    $address = $this->get('/account/discord/choose')->headers->get('Location');
    parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
    $this->get("/sign-in/discord/callback?code=made-up-code&state={$query['state']}");

    // A kill, feedback, the end of a webhook and the first message in a new channel.
    expect($asked)->toBeGreaterThanOrEqual(4)
        ->and($lines)->not->toBeEmpty()
        ->and(implode("\n", $lines))->not->toContain('of-the-chosen-channel')->not->toContain('of-the-site')->not->toContain('made-up-code');
})->with([
    // The client names the whole address in what it says about a connection that failed.
    'no answer' => [fn (Request $request) => throw new ConnectionException("cURL error 28: Operation timed out for {$request->url()}")],
    'refused' => [fn () => Http::response(['message' => 'Invalid Form Body', 'code' => 50035], 400)],
    'gone' => [fn () => Http::response(['message' => 'Unknown Webhook', 'code' => 10015], 404)],
    'trouble at Discord' => [fn () => Http::response('Bad gateway', 502)],
]);

it('keeps the secret out of the queue and of the failed jobs', function (): void {
    config()->set('queue.default', 'database');
    fakeDiscord(delete: Http::failedConnection('cURL error 28: Operation timed out for '.chosenWebhook()->address()), post: Http::failedConnection());
    $user = User::factory()->create();
    $channel = DiscordChannel::factory()->for($user)->create(['webhook_id' => CHOSEN_WEBHOOK['id'], 'token' => CHOSEN_WEBHOOK['token']]);
    PostKills::dispatch($channel->id, [Kill::factory()->create()->id]);
    $this->actingAs($user)->delete("/account/discord/{$channel->id}")->assertSessionHas('status', 'discord.removed');

    $queued = DB::table('jobs')->pluck('payload')->implode("\n");
    for ($attempt = 0; $attempt < 20 && DB::table('jobs')->exists(); $attempt++) {
        workOffOneJob();
        $this->travel(1)->days();
    }
    $failed = DB::table('failed_jobs')->get();

    expect($failed)->toHaveCount(1)
        ->and($failed[0]->payload)->toContain('DeleteWebhook')
        ->and($failed[0]->exception)->toContain('DiscordUnavailable')
        ->and($queued.json_encode($failed))->not->toContain(CHOSEN_WEBHOOK['token']);
});

it('deletes a webhook as soon as Discord is there again', function (): void {
    $this->freezeSecond();
    config()->set('queue.default', 'database');
    fakeDiscord(delete: Http::sequence()->push('Bad gateway', 502)->push(null, 204));

    DeleteWebhook::dispatch(CHOSEN_WEBHOOK['id'], CHOSEN_WEBHOOK['token']);
    workOffOneJob();
    workOffOneJob();
    Http::assertSentCount(1);

    $this->travel(2)->minutes();
    workOffOneJob();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === chosenWebhook()->address());
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('is content with a webhook that somebody has deleted already', function (): void {
    fakeDiscord(delete: Http::response(['message' => 'Unknown Webhook', 'code' => 10015], 404));

    DeleteWebhook::dispatchSync(CHOSEN_WEBHOOK['id'], CHOSEN_WEBHOOK['token']);

    Http::assertSentCount(1);
});

it('leaves a webhook alone that a person has made by hand', function (): void {
    fakeDiscord();
    $forum = DiscordChannel::factory()->ofSite(ChannelPurpose::Feedback)->create(['is_ours' => false]);
    $this->actingAs(User::factory()->admin()->create())->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);

    $this->delete('/admin/discord/feedback')->assertRedirect(route('admin.discord'));

    $this->assertModelMissing($forum);
    Http::assertNothingSent();
});

it('asks nothing of Discord for a while when it is away or asks for that', function (Closure $trouble, int $atLeast): void {
    $this->freezeSecond();
    $isTrouble = true;
    fakeDiscord(post: function () use (&$isTrouble, $trouble) {
        return $isTrouble ? $trouble() : Http::response(['id' => '1']);
    });
    $discord = app(DiscordApi::class);

    expect(fn () => $discord->post(chosenWebhook(), A_MESSAGE))->toThrow(DiscordUnavailable::class);
    $isTrouble = false;
    $this->travel($atLeast - 1)->seconds();
    // Not another channel either.
    expect(fn () => $discord->post(new Webhook('300000000000000002', str_repeat('b', 68)), A_MESSAGE))->toThrow(DiscordUnavailable::class);
    Http::assertSentCount(1);

    $this->travel(2)->minutes();
    expect($discord->post(chosenWebhook(), A_MESSAGE))->toBe(['id' => '1']);
})->with([
    'no answer' => [fn () => Http::failedConnection(), 30],
    'trouble at Discord' => [fn () => Http::response('Bad gateway', 503), 30],
    'too many requests of the whole site' => [fn () => Http::response(['message' => 'You are being rate limited.', 'retry_after' => 64.57, 'global' => true], 429), 65],
    'too many requests, says the server in front of Discord' => [fn () => Http::response('<html>error 1015</html>', 429, ['Retry-After' => '90']), 90],
    'too many requests, and nothing about how long' => [fn () => Http::response('', 429), 30],
]);

it('sends no message with a webhook that has had its last one for now, and leaves the others alone', function (Closure $lastOne): void {
    $this->freezeSecond();
    fakeDiscord(post: fn (Request $request) => str_contains($request->url(), CHOSEN_WEBHOOK['id']) ? $lastOne() : Http::response(['id' => '1']));
    $discord = app(DiscordApi::class);
    rescue(fn () => $discord->post(chosenWebhook(), A_MESSAGE), report: false);

    $this->travel(2)->seconds();
    expect(fn () => $discord->post(chosenWebhook(), A_MESSAGE))->toThrow(DiscordUnavailable::class)
        ->and($discord->post(new Webhook('300000000000000002', str_repeat('b', 68)), A_MESSAGE))->toBe(['id' => '1'])
        ->and($discord->pausedFor())->toBe(0);
    Http::assertSentCount(2);

    $this->travel(1)->seconds();
    rescue(fn () => $discord->post(chosenWebhook(), A_MESSAGE), report: false);
    Http::assertSentCount(3);
})->with([
    'Discord says so in time' => [fn () => Http::response(['id' => '1'], 200, ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset-After' => '2.4'])],
    'Discord refuses one' => [fn () => Http::response(['message' => 'You are being rate limited.', 'retry_after' => 2.4, 'global' => false], 429)],
]);

it('lets the messages that wait for a webhook come back one after the other', function (): void {
    $this->freezeSecond();
    fakeDiscord(post: Http::response(['message' => 'You are being rate limited.', 'retry_after' => 9.6, 'global' => false], 429));
    $wait = function (): int {
        try {
            app(DiscordApi::class)->post(chosenWebhook(), A_MESSAGE);
        } catch (DiscordUnavailable $exception) {
            return $exception->retryAfter;
        }

        return 0;
    };

    expect([$wait(), $wait(), $wait()])->toBe([10, 12, 14]);
    // Discord is asked again, wants more time, and whoever comes now stands behind those three.
    $this->travel(11)->seconds();
    expect([$wait(), $wait()])->toBe([10, 12]);
    Http::assertSentCount(2);
});

it('works off a crowd of messages for one channel without holding up another, and hardly ever asks in vain', function (bool $saysWhenItIsTheLast): void {
    config()->set('queue.default', 'database');
    $this->freezeSecond();
    [$busy, $other] = DiscordChannel::factory()->count(2)->create()->all();
    $kill = Kill::factory()->create();
    $start = now()->getTimestamp();
    [$taken, $refused, $otherAt] = [[], 0, null];
    // As at Discord: five messages in two seconds for each webhook.
    fakeDiscord(post: function (Request $request) use ($busy, $saysWhenItIsTheLast, $start, &$taken, &$refused, &$otherAt) {
        $now = now()->getTimestamp();

        if (! str_contains($request->url(), $busy->webhook_id)) {
            $otherAt = $now - $start;

            return Http::response(['id' => '1']);
        }

        $inWindow = count(array_filter($taken, fn (int $at): bool => $at > $now - 2));

        if ($inWindow >= 5) {
            $refused++;

            return Http::response(['message' => 'You are being rate limited.', 'retry_after' => 1.4, 'global' => false], 429);
        }

        $taken[] = $now;

        return Http::response(['id' => '1'], 200, $saysWhenItIsTheLast ? ['X-RateLimit-Remaining' => (string) (4 - $inWindow), 'X-RateLimit-Reset-After' => '1.4'] : []);
    });

    foreach (range(1, 40) as $message) {
        PostKills::dispatch($busy->id, [$kill->id]);
    }

    PostKills::dispatch($other->id, [$kill->id]);

    for ($second = 0; $second < 180 && DB::table('jobs')->exists(); $second++) {
        while (DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->exists()) {
            workOffOneJob();
        }

        $this->travel(1)->seconds();
    }

    expect($taken)->toHaveCount(40)
        ->and($otherAt)->toBe(0)
        ->and($refused)->toBeLessThanOrEqual($saysWhenItIsTheLast ? 0 : 10)
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['Discord says which is the last one' => true, 'it does not' => false]);

it('does not wait without an end, whatever Discord says', function (): void {
    $this->freezeSecond();
    fakeDiscord(post: Http::response(['message' => 'You are being rate limited.', 'retry_after' => 10 ** 9, 'global' => true], 429));

    expect(fn () => app(DiscordApi::class)->post(chosenWebhook(), A_MESSAGE))->toThrow(DiscordUnavailable::class)
        ->and(app(DiscordApi::class)->pausedFor())->toBeBetween(1, 24 * 3600);
});

it('waits for the answer of Discord, and lets no message ping anybody', function (): void {
    fakeDiscord();

    app(DiscordApi::class)->post(chosenWebhook(), [...A_MESSAGE, 'allowed_mentions' => ['parse' => ['everyone']]]);

    Http::assertSent(fn (Request $request): bool => $request->url() === chosenWebhook()->address().'?wait=true'
        && $request->data() === [...A_MESSAGE, 'allowed_mentions' => ['parse' => []]]
        && str_starts_with($request->header('User-Agent')[0], 'DiscordBot (http://localhost, '));
});

it('waits a few seconds for Discord at most, and follows no redirect: the secret would go with it', function (): void {
    $asked = [];
    Http::fake(['https://discord.com/*' => function (Request $request, array $options) use (&$asked) {
        $asked = $options;

        return Http::response(['id' => '1']);
    }]);

    app(DiscordApi::class)->post(chosenWebhook(), A_MESSAGE);

    expect($asked['allow_redirects'])->toBeFalse()
        ->and($asked['connect_timeout'])->toBeBetween(1, 5)
        ->and($asked['timeout'])->toBeBetween(1, 10);
});

it('tells a webhook that is gone from one that only refuses a message', function (int $status): void {
    fakeDiscord(post: Http::response(['message' => 'No'], $status));

    expect(fn () => app(DiscordApi::class)->post(chosenWebhook(), A_MESSAGE))->toThrow(WebhookGone::class)
        ->and(app(DiscordApi::class)->pausedFor())->toBe(0);
})->with([401, 404]);

it('knows the address of a webhook, as people copy it in Discord', function (string $address): void {
    expect(Webhook::fromAddress($address))->toEqual(chosenWebhook())
        ->and(Webhook::fromAddress($address)->address())->toBe('https://discord.com/api/v10/webhooks/'.CHOSEN_WEBHOOK['id'].'/'.CHOSEN_WEBHOOK['token']);
})->with(fn (): array => array_map(
    fn (string $start): array => [str_replace(['ID', 'TOKEN'], [CHOSEN_WEBHOOK['id'], CHOSEN_WEBHOOK['token']], $start)],
    [
        'as copied' => 'https://discord.com/api/webhooks/ID/TOKEN',
        'with blanks around it' => "  https://discord.com/api/webhooks/ID/TOKEN \n",
        'the old address' => 'https://discordapp.com/api/webhooks/ID/TOKEN/',
        'from a test version' => 'https://canary.discord.com/api/v10/webhooks/ID/TOKEN',
    ],
));

it('takes no other address for that of a webhook', function (string $address): void {
    expect(Webhook::fromAddress(str_replace(['ID', 'TOKEN'], [CHOSEN_WEBHOOK['id'], CHOSEN_WEBHOOK['token']], $address)))->toBeNull();
})->with([
    'nothing' => '',
    'another site' => 'https://evil.example/api/webhooks/ID/TOKEN',
    'another site that begins like Discord' => 'https://discord.com.evil.example/api/webhooks/ID/TOKEN',
    'another site behind a name' => 'https://discord.com@evil.example/api/webhooks/ID/TOKEN',
    'without encryption' => 'http://discord.com/api/webhooks/ID/TOKEN',
    'something else at Discord' => 'https://discord.com/api/users/ID/TOKEN',
    'a way out of the address' => 'https://discord.com/api/webhooks/ID/../../users/@me',
    'more behind it' => 'https://discord.com/api/webhooks/ID/TOKEN/messages/1',
    'a question behind it' => 'https://discord.com/api/webhooks/ID/TOKEN?wait=true',
    'no secret' => 'https://discord.com/api/webhooks/ID',
    'two lines' => "https://discord.com/api/webhooks/ID/TOKEN\nhttps://evil.example",
]);
