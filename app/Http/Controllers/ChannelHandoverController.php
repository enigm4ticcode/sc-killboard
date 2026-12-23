<?php

namespace App\Http\Controllers;

use App\Services\Discord\Handover;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * On the account page: passing a channel in Discord on to somebody who was invited to it, and taking one over.
 */
class ChannelHandoverController extends Controller
{
    public function __construct(private readonly Handover $handover) {}

    /**
     * The page shows the offer in the place of the question, so there is a message only when there is none.
     */
    public function offer(Request $request, string $channel, string $guest): RedirectResponse
    {
        return $this->handover->offer($request->user(), (int) $channel, (int) $guest)
            ? to_route('account')
            : to_route('account')->with('error', 'discord.no_offer');
    }

    public function takeBack(Request $request, string $channel): RedirectResponse
    {
        $request->user()->discordChannels()->whereKey((int) $channel)->first()?->guests()->update(['offered_at' => null]);

        return to_route('account');
    }

    public function accept(Request $request, string $channel): RedirectResponse
    {
        return $this->handover->accept($request->user(), (int) $channel)
            ? to_route('account')->with('status', 'discord.taken_over')
            : to_route('account')->with('error', 'discord.offer_gone');
    }

    public function decline(Request $request, string $channel): RedirectResponse
    {
        $request->user()->channelVisits()->where('discord_channel_id', (int) $channel)->update(['offered_at' => null]);

        return to_route('account');
    }
}
