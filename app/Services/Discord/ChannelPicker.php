<?php

namespace App\Services\Discord;

use App\Enums\ChannelPurpose;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Lets a person choose one of their servers in Discord and a channel in it, on a page of Discord's own, which knows
 * where they may do that. Discord then makes a webhook for that channel and hands it to the site. The site is told
 * nothing else: not which servers there are, and not what the chosen one is called.
 *
 * Discord sends people back only to addresses it was told of, so this one uses the address of the sign-in
 * (DiscordSignInController::callback). A secret that is kept in the session tells the two apart, and makes sure that
 * the answer belongs to the browser that asked: otherwise somebody could have another person's kills posted in a
 * channel of their own.
 */
class ChannelPicker
{
    private const string SESSION = 'discord_channel';

    public static function isSetUp(): bool
    {
        return filled(config('services.discord.client_id')) && filled(config('services.discord.client_secret'));
    }

    /**
     * The address of Discord's page.
     */
    public function address(Request $request, ChannelPurpose $purpose): string
    {
        $state = Str::random(40);
        $request->session()->put(self::SESSION, ['state' => $state, 'purpose' => $purpose->value, 'user' => $request->user()->id]);

        return 'https://discord.com/oauth2/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => config('services.discord.client_id'),
            'scope' => 'webhook.incoming',
            'redirect_uri' => config('services.discord.redirect'),
            'state' => $state,
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * Whether Discord sends somebody back here who was to choose a channel, and not to sign in.
     */
    public function isAnswer(Request $request): bool
    {
        $state = $request->query('state');
        $asked = $request->session()->get(self::SESSION);

        return is_string($state) && is_array($asked) && hash_equals($asked['state'], $state)
            && $request->user()?->id === $asked['user'];
    }

    /**
     * What the channel is for. The answer counts once.
     */
    public function take(Request $request): ChannelPurpose
    {
        return ChannelPurpose::from($request->session()->pull(self::SESSION)['purpose']);
    }
}
