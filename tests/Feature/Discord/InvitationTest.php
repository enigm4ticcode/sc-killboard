<?php

use App\Enums\AuditAction;
use App\Jobs\PostKills;
use App\Models\AuditEntry;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use App\Services\Discord\Channels;
use App\Services\Discord\ChoiceOutcome;
use App\Services\Discord\Invitations;
use App\Services\Discord\KillAnnouncer;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;

require_once __DIR__.'/discord.php';

/*
| Rhea has chosen the channel "Sample Wing" in Discord and sends its invitation to others.
*/
beforeEach(function (): void {
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
    $this->rhea = User::factory()->create(['name' => 'Rhea']);
    $this->channel = DiscordChannel::factory()->for($this->rhea)->shared('Sample Wing')->create();
    $this->link = "/join/{$this->channel->invitation}";
});

function stateOfPage(string $link): string
{
    return test()->get($link)->inertiaProps('state');
}

it('makes a link for a channel that has a name, and a new one in the place of the old', function (): void {
    $channel = DiscordChannel::factory()->for($this->rhea)->create();
    $address = "/account/discord/{$channel->id}/invitation";
    $this->actingAs($this->rhea);

    $this->post($address)->assertRedirect(route('account'))->assertSessionHas('error', 'discord.no_link');
    expect($channel->fresh()->invitation)->toBeNull();

    $channel->update(['name' => 'Another Wing']);
    $this->post($address)->assertRedirect(route('account'))->assertSessionMissing('error');
    $first = $channel->fresh()->invitation;
    expect($first)->toMatch('/^[A-Za-z0-9]{24}$/');
    $this->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.channels.1.invitation', "http://localhost/join/{$first}")->where('discord.channels.1.guests', []));

    $guest = ChannelGuest::factory()->for($channel, 'channel')->create();
    $this->post($address)->assertRedirect(route('account'));
    expect($channel->fresh()->invitation)->not->toBe($first);
    $this->get("/join/{$first}")->assertNotFound();
    $this->assertModelExists($guest);
});

it('makes no link for somebody else\'s channel, one that stopped working, or somebody who is banned', function (): void {
    $before = $this->channel->invitation;

    $this->post("/account/discord/{$this->channel->id}/invitation")->assertRedirect(route('sign-in'));
    $this->actingAs(User::factory()->create())->post("/account/discord/{$this->channel->id}/invitation");
    expect($this->channel->fresh()->invitation)->toBe($before);

    $this->channel->update(['failure' => 'gone']);
    $this->actingAs($this->rhea)->post("/account/discord/{$this->channel->id}/invitation");
    expect($this->channel->fresh()->invitation)->toBe($before);

    $this->channel->update(['failure' => null]);
    $this->rhea->forceFill(['banned_at' => now()])->save();
    $this->post("/account/discord/{$this->channel->id}/invitation")->assertSessionHas('error', 'banned');
    expect($this->channel->fresh()->invitation)->toBe($before);
});

it('shows anybody with the link who invites them to what, and nothing that would let them post there', function (): void {
    $answer = $this->get($this->link)->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('JoinChannel')
        ->where('invitation', ['url' => $this->link, 'channel' => 'Sample Wing', 'owner' => 'Rhea'])
        ->where('state', 'open')
        ->where('hasApp', false));

    expect($answer->getContent())->not->toContain($this->channel->webhook_id)->not->toContain($this->channel->token)->not->toContain($this->channel->channel_id);
});

it('says when an invitation does not work', function (Closure $spoil): void {
    $link = $spoil($this->channel) ?? $this->link;

    $this->get($link)->assertNotFound()->assertInertia(fn (Page $page) => $page->component('JoinChannel')->where('invitation', null)->where('state', 'gone'));
    $this->actingAs(User::factory()->create())->post($link)->assertRedirect(url($link));

    expect(ChannelGuest::query()->count())->toBe(0);
})->with([
    'a made-up one' => [fn (): string => '/join/'.str_repeat('x', 24)],
    'one that is none' => [fn (): string => '/join/x'],
    'the channel was taken back' => [function (DiscordChannel $channel): void {
        $channel->delete();
    }],
    'the channel stopped working' => [function (DiscordChannel $channel): void {
        $channel->update(['failure' => 'gone']);
    }],
    'whoever sent it is banned' => [function (DiscordChannel $channel): void {
        $channel->user->forceFill(['banned_at' => now()])->save();
    }],
]);

it('signs somebody in and brings them back', function (): void {
    $this->get("{$this->link}/sign-in")->assertRedirect(route('sign-in.discord'))->assertSessionHas('url.intended', url($this->link));
    $this->actingAs(User::factory()->create())->get("{$this->link}/sign-in")->assertRedirect(url($this->link));
});

it('lets somebody join once, and shows it to both', function (): void {
    $maru = User::factory()->create(['name' => 'Maru']);
    $maru->createToken('Gaming PC');
    Player::factory()->for($maru)->count(2)->sequence(['name' => 'Vex_99'], ['name' => 'Maru_Sample'])->create();
    $this->post($this->link)->assertRedirect(route('sign-in'));

    $this->actingAs($maru)->post($this->link)->assertRedirect(route('account'))->assertSessionHas('status', 'discord.joined');
    $this->post($this->link)->assertRedirect(url($this->link));

    $guest = ChannelGuest::query()->sole();
    expect($guest)->user_id->toBe($maru->id)->discord_channel_id->toBe($this->channel->id)
        ->and(stateOfPage($this->link))->toBe('already')
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::ChannelJoined)->account_id->toBe($maru->id)->details->toBe(['account' => $this->rhea->id]);

    $this->get('/account')->assertInertia(fn (Page $page) => $page
        ->where('discord.channels', [])
        ->where('discord.joined', [['id' => $this->channel->id, 'name' => 'Sample Wing', 'url' => $this->channel->url(), 'works' => true, 'owner' => 'Rhea', 'offered' => false]]));
    $this->actingAs($this->rhea)->get('/account')->assertInertia(fn (Page $page) => $page
        ->where('discord.joined', [])
        ->where('discord.channels.0.guests', [['id' => $guest->id, 'name' => 'Maru', 'pilots' => ['Maru_Sample', 'Vex_99'], 'offered' => false]]));
});

it('sends whoever has joined without the app to the page with it', function (): void {
    $maru = User::factory()->create();

    $this->actingAs($maru)->get($this->link)->assertInertia(fn (Page $page) => $page->where('hasApp', false));
    $this->post($this->link)->assertRedirect(route('app'))->assertSessionHas('status', 'discord.joined_no_app');

    $maru->createToken('Gaming PC');
    $this->get($this->link)->assertInertia(fn (Page $page) => $page->where('hasApp', true));
});

it('lets somebody join the same channel in Discord anew when the way they had there stopped working', function (): void {
    $maru = User::factory()->create();
    $stopped = DiscordChannel::factory()->shared()->create(['channel_id' => $this->channel->channel_id, 'failure' => 'gone']);
    $elsewhere = DiscordChannel::factory()->shared()->create(['failure' => 'gone']);
    $unknown = DiscordChannel::factory()->shared()->create(['channel_id' => null, 'failure' => 'gone']);

    foreach ([$stopped, $elsewhere, $unknown] as $channel) {
        ChannelGuest::factory()->for($maru)->for($channel, 'channel')->create();
    }

    // The one that is no longer needed makes room.
    DiscordChannel::factory()->for($maru)->count(Channels::MOST - 3)->create();

    $this->actingAs($maru);
    expect(stateOfPage($this->link))->toBe('open');
    $this->post($this->link);

    expect($maru->channelVisits()->pluck('discord_channel_id')->all())->toEqualCanonicalizing([$this->channel->id, $elsewhere->id, $unknown->id]);
});

it('ends nobody\'s other invitations when Discord did not say which channel it is', function (): void {
    $this->channel->update(['channel_id' => null]);
    $visit = ChannelGuest::factory()->for(DiscordChannel::factory()->shared()->create(['channel_id' => null, 'failure' => 'gone']), 'channel')->create();

    $this->actingAs($visit->user)->post($this->link);

    expect($visit->user->channelVisits()->count())->toBe(2);
});

it('lets somebody join whose own way to the same channel stopped working, and keeps that one for them to mend', function (): void {
    $own = DiscordChannel::factory()->shared()->create(['channel_id' => $this->channel->channel_id, 'failure' => 'gone']);

    $this->actingAs($own->user)->post($this->link);

    expect($own->user->channelVisits()->sole()->discord_channel_id)->toBe($this->channel->id);
    $this->assertModelExists($own);
});

it('lets nobody join a channel that changed since they opened the page', function (Closure $change): void {
    $channel = app(Invitations::class)->find($this->channel->invitation);
    $change($this->channel);

    expect(app(Invitations::class)->join(User::factory()->create(), $channel))->toBe(ChoiceOutcome::Failed)
        ->and(ChannelGuest::query()->count())->toBe(0);
})->with([
    'it was taken back' => [fn (DiscordChannel $channel) => $channel->delete()],
    'it stopped working' => [fn (DiscordChannel $channel) => $channel->update(['failure' => 'gone'])],
    'there is a new link' => [fn (DiscordChannel $channel) => app(Invitations::class)->renew($channel)],
]);

it('lets nobody join who has no use for it or no room, and says why', function (string $state, Closure $prepare): void {
    $maru = User::factory()->create();
    $who = $prepare($maru, $this->channel) ?? $maru;
    $before = ChannelGuest::query()->count();

    $this->actingAs($who);
    expect(stateOfPage($this->link))->toBe($state);
    $this->post($this->link)->assertRedirect(url($this->link));
    expect(ChannelGuest::query()->count())->toBe($before);
})->with([
    'their own' => ['own', fn (User $maru, DiscordChannel $channel): User => $channel->user],
    'they chose the same channel themselves' => ['already', function (User $maru, DiscordChannel $channel): void {
        DiscordChannel::factory()->for($maru)->create(['channel_id' => $channel->channel_id]);
    }],
    'somebody else invited them to the same channel' => ['already', function (User $maru, DiscordChannel $channel): void {
        ChannelGuest::factory()->for($maru)->for(DiscordChannel::factory()->shared()->create(['channel_id' => $channel->channel_id]), 'channel')->create();
    }],
    'as many as are possible, their own and others\'' => ['too_many', function (User $maru): void {
        DiscordChannel::factory()->for($maru)->count(Channels::MOST - 1)->create();
        ChannelGuest::factory()->for($maru)->create();
    }],
]);

it('lets nobody join who is banned', function (): void {
    $banned = User::factory()->create();
    $banned->forceFill(['banned_at' => now()])->save();

    $this->actingAs($banned)->post($this->link)->assertRedirect(route('account'))->assertSessionHas('error', 'banned');

    expect(ChannelGuest::query()->count())->toBe(0);
});

it('has room for a certain number of players', function (): void {
    ChannelGuest::factory()->for($this->channel, 'channel')->count(Invitations::GUESTS)->create();

    $this->actingAs(User::factory()->create());
    expect(stateOfPage($this->link))->toBe('full');
    $this->post($this->link)->assertRedirect(url($this->link));
    expect($this->channel->guests()->count())->toBe(Invitations::GUESTS);
});

it('counts the channels of others when somebody chooses one of their own', function (): void {
    $maru = User::factory()->create();
    DiscordChannel::factory()->for($maru)->count(Channels::MOST - 1)->create();
    ChannelGuest::factory()->for($maru)->for($this->channel, 'channel')->create();

    $this->actingAs($maru)->get('/account/discord/choose')->assertRedirect(route('account'))->assertSessionHas('error', 'discord.too_many');
});

it('posts a guest\'s kill in the channel they joined, once in each channel of Discord', function (): void {
    fakeDiscord();
    $maru = User::factory()->create();
    $own = DiscordChannel::factory()->for($maru)->create();
    $sameAsOwn = DiscordChannel::factory()->shared()->create(['channel_id' => $own->channel_id]);
    [$first, $second] = DiscordChannel::factory()->count(2)->create(['channel_id' => null])->all();

    foreach ([$this->channel, $sameAsOwn, $first, $second] as $channel) {
        ChannelGuest::factory()->for($maru)->for($channel, 'channel')->create();
    }

    $kill = Kill::factory()->create();
    PostKills::dispatch($this->channel->id, [$kill->id], $maru->id);
    expect(messagesTo($this->channel))->toHaveCount(1);

    Queue::fake();
    app(KillAnnouncer::class)->announce($maru, [$kill->id]);

    $jobs = Queue::pushed(PostKills::class)->map(fn (PostKills $job): array => [$job->channelId, $job->guestId])->all();
    expect($jobs)->toEqualCanonicalizing([[$this->channel->id, $maru->id], [$own->id, null], [$first->id, $maru->id], [$second->id, $maru->id]]);
});

it('no longer posts the kills of a guest who left while the message waited', function (): void {
    fakeDiscord();
    $guest = ChannelGuest::factory()->for($this->channel, 'channel')->create();
    $kill = Kill::factory()->create();
    $guest->delete();

    PostKills::dispatch($this->channel->id, [$kill->id], $guest->user_id);
    expect(messagesTo())->toBe([]);

    PostKills::dispatch($this->channel->id, [$kill->id]);
    expect(messagesTo())->toHaveCount(1);
});

it('still does the posts that waited from before there were guests', function (): void {
    fakeDiscord();
    $kill = Kill::factory()->create();
    $old = serialize(new PostKills($this->channel->id, [$kill->id]));
    // Written like this, one from the version before is the same.
    expect($old)->not->toContain('guestId');

    dispatch_sync(unserialize($old));

    expect(messagesTo($this->channel))->toHaveCount(1);
});

it('lets a guest leave', function (): void {
    $guest = ChannelGuest::factory()->for($this->channel, 'channel')->create();
    $stays = ChannelGuest::factory()->for($this->channel, 'channel')->create();

    $this->actingAs($guest->user)->delete("/account/discord/{$this->channel->id}/visit")->assertRedirect(route('account'))->assertSessionHas('status', 'discord.removed');
    // In a second tab, where it is still shown.
    $this->delete("/account/discord/{$this->channel->id}/visit")->assertRedirect(route('account'));

    $this->assertModelMissing($guest);
    $this->assertModelExists($stays);
    expect($this->channel->fresh()->invitation)->toBe($this->channel->invitation)
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::ChannelLeft)->account_id->toBe($guest->user_id)->details->toBe(['account' => $this->rhea->id]);
});

it('sends a guest away for good: the link they came with ends too', function (): void {
    [$guest, $stays] = ChannelGuest::factory()->for($this->channel, 'channel')->count(2)->create()->all();

    // Only whoever chose the channel can.
    $this->actingAs($stays->user)->delete("/account/discord/{$this->channel->id}/guests/{$guest->id}");
    $this->assertModelExists($guest);

    $this->actingAs($this->rhea)->delete("/account/discord/{$this->channel->id}/guests/{$guest->id}")->assertRedirect(route('account'))->assertSessionHas('status', 'discord.dismissed');

    $this->assertModelMissing($guest);
    $this->assertModelExists($stays);
    $this->actingAs($guest->user)->post($this->link);
    $second = $this->channel->fresh()->invitation;
    expect(ChannelGuest::query()->count())->toBe(1)
        ->and($second)->not->toBeNull()->not->toBe($this->channel->invitation);

    // Somebody who has just left by themselves still has the link, and is not to come back either.
    $this->actingAs($this->rhea)->delete("/account/discord/{$this->channel->id}/guests/{$guest->id}")->assertSessionHas('status', 'discord.dismissed');
    expect($this->channel->fresh()->invitation)->not->toBeNull()->not->toBe($second);
    // A guest of another channel is none of this one.
    $elsewhere = ChannelGuest::factory()->create();
    $this->delete("/account/discord/{$this->channel->id}/guests/{$elsewhere->id}");
    $this->assertModelExists($elsewhere);
});

it('ends for everybody when the channel is taken back, and for a guest who deletes their account', function (bool $isBanned): void {
    fakeDiscord();
    [$guest, $stays] = ChannelGuest::factory()->for($this->channel, 'channel')->count(2)->create()->all();
    // The row of a banned account stays, so that the ban does.
    $guest->user->forceFill(['banned_at' => $isBanned ? now() : null])->save();

    $this->actingAs($guest->user)->delete('/account')->assertRedirect(route('home'));
    $this->assertModelMissing($guest);
    $this->assertModelExists($stays);

    $this->actingAs($this->rhea)->delete("/account/discord/{$this->channel->id}");
    expect(ChannelGuest::query()->count())->toBe(0);
})->with(['a guest' => false, 'a banned one' => true]);
