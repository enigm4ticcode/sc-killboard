<?php

namespace App\Http\Controllers;

use App\Enums\ChannelPurpose;
use App\Http\Requests\ChannelNameRequest;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\Channels;
use App\Services\Discord\Invitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The channels in Discord that get a player's new kills, on their account page: their own, with whom they have invited,
 * and those of others.
 */
class DiscordChannelController extends Controller
{
    /**
     * To Discord's page, where the person chooses. ChosenChannelController goes on when they come back.
     */
    public function choose(Request $request, ChannelPicker $picker): RedirectResponse
    {
        if (! ChannelPicker::isSetUp()) {
            return to_route('account')->with('error', 'discord.failed');
        }

        // One of their own that has stopped working can be chosen again, and makes them no more.
        if (DiscordChannel::query()->forKillsOf($request->user())->count() >= Channels::MOST
            && $request->user()->discordChannels()->whereNotNull('failure')->doesntExist()) {
            return to_route('account')->with('error', 'discord.too_many');
        }

        return redirect()->away($picker->address($request, ChannelPurpose::Kills));
    }

    public function destroy(Request $request, string $channel, Channels $channels): RedirectResponse
    {
        // One that is gone already, taken back in another tab, is what the visitor wanted. A number that is too long for
        // a channel becomes the largest there is, which none has.
        $request->user()->discordChannels()->whereKey((int) $channel)->get()->each($channels->remove(...));

        return to_route('account')->with('status', 'discord.removed');
    }

    public function rename(ChannelNameRequest $request, string $channel): RedirectResponse
    {
        $request->user()->discordChannels()->whereKey((int) $channel)->first()?->update($request->safe(['name']));

        return to_route('account')->with('status', 'discord.named');
    }

    /**
     * Makes a link with which others can have their kills posted there too, or a new one in the place of the old.
     */
    public function invite(Request $request, string $channel, Invitations $invitations): RedirectResponse
    {
        $found = $request->user()->discordChannels()->working()->whereNotNull('name')->whereKey((int) $channel)->first();

        if ($found === null) {
            return to_route('account');
        }

        $isNew = $found->invitation !== null;
        $invitations->renew($found);

        return $isNew ? to_route('account')->with('status', 'discord.new_link') : to_route('account');
    }

    /**
     * Sends somebody away who was invited. The link they came with ends too, or they could come back at once.
     */
    public function dismiss(Request $request, string $channel, string $guest, Invitations $invitations): RedirectResponse
    {
        $found = ChannelGuest::query()->whereKey((int) $guest)->where('discord_channel_id', (int) $channel)
            ->whereRelation('channel', 'user_id', $request->user()->id)->first();

        if ($found !== null) {
            $invitations->end($found);
            $invitations->renew($found->channel);
        }

        return to_route('account')->with('status', 'discord.dismissed');
    }

    /**
     * For whoever was invited and no longer wants their kills there.
     */
    public function leave(Request $request, string $channel, Invitations $invitations): RedirectResponse
    {
        $request->user()->channelVisits()->where('discord_channel_id', (int) $channel)->get()->each($invitations->end(...));

        return to_route('account')->with('status', 'discord.removed');
    }
}
