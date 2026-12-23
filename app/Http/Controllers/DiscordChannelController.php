<?php

namespace App\Http\Controllers;

use App\Enums\ChannelPurpose;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\Channels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The channels in Discord that get a player's new kills, on their account page.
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

        if ($request->user()->discordChannels()->count() >= Channels::MOST) {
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
}
