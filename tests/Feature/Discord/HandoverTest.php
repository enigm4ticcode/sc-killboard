<?php

use App\Enums\AuditAction;
use App\Jobs\PostKills;
use App\Models\AuditEntry;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\EndedChannel;
use App\Models\Kill;
use App\Models\User;
use App\Services\Discord\Channels;
use App\Services\Discord\Handover;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Inertia\Testing\AssertableInertia as Page;

require_once __DIR__.'/discord.php';

/*
| Rhea runs the channel "Sample Wing". Maru and Vex have joined it.
*/
beforeEach(function (): void {
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
    [$this->rhea, $this->maru, $this->vex] = array_map(fn (string $name): User => User::factory()->create(['name' => $name]), ['Rhea', 'Maru', 'Vex']);
    $this->channel = DiscordChannel::factory()->for($this->rhea)->shared('Sample Wing')->create();
    $this->guest = ChannelGuest::factory()->for($this->maru)->for($this->channel, 'channel')->create();
    $this->stays = ChannelGuest::factory()->for($this->vex)->for($this->channel, 'channel')->create();
    $this->address = "/account/discord/{$this->channel->id}";
});

it('hands a channel over to a guest who agrees, and everybody stays', function (): void {
    fakeDiscord();
    $this->actingAs($this->rhea)->post("{$this->address}/guests/{$this->guest->id}/offer")->assertRedirect(route('account'))->assertSessionMissing('error');

    // Nothing has changed yet, and both see that it is offered.
    expect($this->channel->fresh()->user_id)->toBe($this->rhea->id);
    $this->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.channels.0.guests.0.offered', true)->where('discord.channels.0.guests.1.offered', false));
    $this->actingAs($this->vex)->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.joined.0.offered', false));
    $this->actingAs($this->maru)->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.joined.0.offered', true)->where('discord.joined.0.owner', 'Rhea'));

    $this->post("{$this->address}/visit/offer")->assertRedirect(route('account'))->assertSessionHas('status', 'discord.taken_over');

    expect($this->channel->fresh())->user_id->toBe($this->maru->id)->name->toBe('Sample Wing')->invitation->toBe($this->channel->invitation)->webhook_id->toBe($this->channel->webhook_id)
        ->and($this->channel->guests()->pluck('user_id')->all())->toEqualCanonicalizing([$this->vex->id, $this->rhea->id])
        ->and($this->channel->guests()->whereNotNull('offered_at')->exists())->toBeFalse()
        ->and(EndedChannel::query()->exists())->toBeFalse()
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::ChannelTakenOver)->account_id->toBe($this->maru->id)->details->toBe(['account' => $this->rhea->id]);
    $this->get('/account')->assertInertia(fn (Page $page) => $page->has('discord.channels', 1)->has('discord.channels.0.guests', 2)->where('discord.joined', []));
    $this->get("/join/{$this->channel->invitation}")->assertInertia(fn (Page $page) => $page->where('invitation.owner', 'Maru'));

    // It is no longer Rhea's to stop, but Rhea can leave.
    $this->actingAs($this->rhea)->delete($this->address);
    $this->assertModelExists($this->channel);
    $this->delete("{$this->address}/visit");
    expect($this->channel->guests()->pluck('user_id')->all())->toBe([$this->vex->id]);
});

it('goes on posting for everybody, also what waited while it was handed over', function (): void {
    fakeDiscord();
    $kills = Kill::factory()->count(3)->create();
    app(Handover::class)->offer($this->rhea, $this->channel->id, $this->guest->id);
    app(Handover::class)->accept($this->maru, $this->channel->id);

    PostKills::dispatch($this->channel->id, [$kills[0]->id]);
    PostKills::dispatch($this->channel->id, [$kills[1]->id], $this->maru->id);
    PostKills::dispatch($this->channel->id, [$kills[2]->id], $this->vex->id);

    expect(messagesTo($this->channel))->toHaveCount(3);
});

it('is offered to one at a time, and either side can end the offer', function (): void {
    $offered = fn (): array => $this->channel->guests()->whereNotNull('offered_at')->pluck('user_id')->all();
    $this->actingAs($this->rhea)->post("{$this->address}/guests/{$this->guest->id}/offer");
    $this->post("{$this->address}/guests/{$this->stays->id}/offer");
    expect($offered())->toBe([$this->vex->id]);

    // Not Maru's any more, so there is nothing to refuse or to take.
    $this->actingAs($this->maru)->delete("{$this->address}/visit/offer");
    expect($offered())->toBe([$this->vex->id]);
    $this->post("{$this->address}/visit/offer")->assertRedirect(route('account'))->assertSessionHas('error', 'discord.offer_gone');

    $this->actingAs($this->vex)->delete("{$this->address}/visit/offer")->assertRedirect(route('account'));
    expect($offered())->toBe([]);

    $this->actingAs($this->rhea)->post("{$this->address}/guests/{$this->stays->id}/offer");
    $this->delete("{$this->address}/offer")->assertRedirect(route('account'));
    expect($offered())->toBe([]);
    $this->actingAs($this->vex)->post("{$this->address}/visit/offer")->assertSessionHas('error', 'discord.offer_gone');

    expect($this->channel->fresh()->user_id)->toBe($this->rhea->id)->and($this->channel->guests()->count())->toBe(2);
});

it('is offered by nobody but whoever runs it, and to nobody but its guests', function (): void {
    $elsewhere = ChannelGuest::factory()->create();

    $this->actingAs($this->rhea)->post("{$this->address}/guests/{$elsewhere->id}/offer")->assertRedirect(route('account'))->assertSessionHas('error', 'discord.no_offer');
    $this->post("/account/discord/{$elsewhere->discord_channel_id}/guests/{$elsewhere->id}/offer")->assertSessionHas('error', 'discord.no_offer');
    $this->actingAs($this->maru)->post("{$this->address}/guests/{$this->guest->id}/offer")->assertSessionHas('error', 'discord.no_offer');
    expect(ChannelGuest::query()->whereNotNull('offered_at')->exists())->toBeFalse();

    // Taking an offer back is for whoever made it.
    $this->actingAs($this->rhea)->post("{$this->address}/guests/{$this->guest->id}/offer");
    $this->actingAs($this->vex)->delete("{$this->address}/offer");
    expect($this->guest->fresh()->offered_at)->not->toBeNull();
});

it('is neither offered nor taken over by somebody who is banned', function (): void {
    $this->guest->update(['offered_at' => now()]);
    $this->maru->forceFill(['banned_at' => now()])->save();
    $this->actingAs($this->maru)->post("{$this->address}/visit/offer");

    $this->rhea->forceFill(['banned_at' => now()])->save();
    $this->actingAs($this->rhea)->post("{$this->address}/guests/{$this->stays->id}/offer");

    expect($this->channel->fresh()->user_id)->toBe($this->rhea->id)->and($this->stays->fresh()->offered_at)->toBeNull();
});

it('tells everybody who had joined that a channel has ended, and by whom, until they have read it', function (): void {
    fakeDiscord();
    $this->actingAs($this->rhea)->delete($this->address)->assertRedirect(route('account'));

    $this->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.ended', []));
    $ended = $this->maru->endedChannels()->sole();
    $this->actingAs($this->maru)->get('/account')
        ->assertInertia(fn (Page $page) => $page->where('discord.ended', [['id' => $ended->id, 'name' => 'Sample Wing', 'owner' => 'Rhea']])->where('discord.joined', []));

    // Everybody clears their own.
    $this->delete("/account/discord/ended/{$this->vex->endedChannels()->sole()->id}");
    $this->delete("/account/discord/ended/{$ended->id}")->assertRedirect(route('account'));
    $this->get('/account')->assertInertia(fn (Page $page) => $page->where('discord.ended', []));
    expect(EndedChannel::query()->pluck('user_id')->all())->toBe([$this->vex->id]);
});

it('tells them too when the account of whoever ran it is deleted, without a name', function (bool $isBanned): void {
    fakeDiscord();
    // The row of a banned account stays, so that the ban does.
    $this->rhea->forceFill(['banned_at' => $isBanned ? now() : null])->save();
    $this->actingAs($this->rhea)->delete('/account')->assertRedirect(route('home'));

    $this->actingAs($this->maru)->get('/account')
        ->assertInertia(fn (Page $page) => $page->has('discord.ended', 1)->where('discord.ended.0.name', 'Sample Wing')->where('discord.ended.0.owner', null));
    expect($this->vex->endedChannels()->count())->toBe(1);
})->with(['a player' => false, 'a banned one' => true]);

it('tells nobody who left, was sent away or chose to stop by themselves', function (): void {
    fakeDiscord();
    $this->actingAs($this->maru)->delete("{$this->address}/visit");
    $this->actingAs($this->rhea)->delete("{$this->address}/guests/{$this->stays->id}");
    $this->delete($this->address);

    expect(EndedChannel::query()->exists())->toBeFalse();
});

it('does not stop a channel that somebody has just taken over', function (): void {
    $asRheaSawIt = $this->channel->fresh();
    app(Handover::class)->offer($this->rhea, $this->channel->id, $this->guest->id);
    app(Handover::class)->accept($this->maru, $this->channel->id);

    app(Channels::class)->remove($asRheaSawIt);

    $this->assertModelExists($this->channel);
    expect(EndedChannel::query()->exists())->toBeFalse()->and(AuditEntry::query()->where('action', AuditAction::ChannelRemoved)->exists())->toBeFalse();
});

it('keeps nothing of somebody who deletes their account', function (): void {
    fakeDiscord();
    EndedChannel::factory()->for($this->maru)->create();
    $this->maru->forceFill(['banned_at' => now()])->save();

    $this->actingAs($this->maru)->delete('/account');

    expect(EndedChannel::query()->exists())->toBeFalse()->and($this->channel->guests()->pluck('user_id')->all())->toBe([$this->vex->id]);
});

it('deletes a notice that nobody has read for a year', function (): void {
    EndedChannel::factory()->create(['created_at' => now()->subDays(EndedChannel::KEEP_DAYS + 1)]);
    $recent = EndedChannel::factory()->create(['created_at' => now()->subDays(EndedChannel::KEEP_DAYS - 1)]);

    $event = collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event): bool => $event->description === 'delete old notices of ended channels');
    assert($event instanceof CallbackEvent);
    $event->run(app());

    expect(EndedChannel::query()->pluck('id')->all())->toBe([$recent->id]);
});
