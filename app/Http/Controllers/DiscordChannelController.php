<?php

namespace App\Http\Controllers;

use App\Enums\ChannelPurpose;
use App\Http\Requests\ChannelNameRequest;
use App\Models\DiscordChannel;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\Channels;
use App\Services\Discord\Invitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The channels in Discord that get a player's new kills, on their account page: their own, with whom they have invited,
 * and those of others.
 */
class DiscordChannelController extends Controller
{
    /**
     * To Discord's page, where the person chooses. ChosenChannelController goes on when they come back.
     */
    public function choose(Request $request, ChannelPicker $picker): Response
    {
        if (! ChannelPicker::isSetUp()) {
            return to_route('account')->with('error', 'discord.failed');
        }

        // One of their own that has stopped working can be chosen again, and makes them no more.
        if (DiscordChannel::query()->forKillsOf($request->user())->count() >= Channels::MOST
            && $request->user()->discordChannels()->whereNotNull('failure')->doesntExist()) {
            return to_route('account')->with('error', 'discord.too_many');
        }

        // A page gets here too, after somebody agreed to the terms of use, and cannot follow to another site by itself.
        return Inertia::location($picker->address($request, ChannelPurpose::Kills));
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
            return to_route('account')->with('error', 'discord.no_link');
        }

        $invitations->renew($found);

        // The page shows the link where the button was pressed.
        return to_route('account');
    }

    /**
     * Sends somebody away who was invited. The link they came with ends too, or they could come back at once.
     */
    public function dismiss(Request $request, string $channel, string $guest, Invitations $invitations): RedirectResponse
    {
        $found = $request->user()->discordChannels()->whereNotNull('invitation')->whereKey((int) $channel)->first();

        if ($found !== null) {
            // None when they have left by themselves in the meantime. They still have the link.
            $found->guests()->whereKey((int) $guest)->get()->each($invitations->end(...));
            $invitations->renew($found);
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

    /**
     * They have read that a channel they had joined has ended.
     */
    public function clear(Request $request, string $ended): RedirectResponse
    {
        $request->user()->endedChannels()->whereKey((int) $ended)->delete();

        return to_route('account');
    }
}
