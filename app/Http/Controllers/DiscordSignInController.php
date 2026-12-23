<?php

namespace App\Http\Controllers;

use App\Enums\ChannelPurpose;
use App\Models\User;
use App\Services\Discord\ChannelPicker;
use App\Services\SignIn;
use App\Services\Terms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * Sign-in with Discord. Only the public profile is asked for: no email, no servers.
 *
 * Discord sends people back to one address only, so whoever chose a channel for the site's messages comes back here too
 * and is passed on (App\Services\Discord\ChannelPicker).
 */
class DiscordSignInController extends Controller
{
    public function show(Request $request, SignIn $signIn): Response|RedirectResponse
    {
        if ($request->user() !== null) {
            return $signIn->onwards($request->user());
        }

        return Inertia::render('SignIn', ['configured' => self::isConfigured()]);
    }

    public function redirect(): SymfonyRedirect
    {
        if (! self::isConfigured()) {
            return to_route('sign-in')->with('error', 'sign_in.failed');
        }

        return Socialite::driver('discord')->setScopes(['identify'])->redirect();
    }

    public function callback(Request $request, ChannelPicker $picker, ChosenChannelController $channels, SignIn $signIn): RedirectResponse
    {
        if ($picker->isAnswer($request)) {
            return Terms::areAgreedBy($request->user()) ? $channels($request) : $this->agreeFirst($request, $picker);
        }

        if ($request->query('error') === 'access_denied') {
            return $this->notSignedIn($request, 'sign_in.cancelled');
        }

        if (! self::isConfigured() || $request->has('error')) {
            return $this->notSignedIn($request, 'sign_in.failed');
        }

        try {
            $profile = Socialite::driver('discord')->user();
        } catch (Throwable $exception) {
            Log::warning('Discord sign-in failed', ['exception' => $exception->getMessage()]);

            return $this->notSignedIn($request, 'sign_in.failed');
        }

        $profile = [
            'discord_id' => (string) $profile->getId(),
            'name' => Str::limit(($profile->getRaw()['global_name'] ?? null) ?: $profile->getName(), 64, ''),
            'avatar' => $profile->getAvatar(),
        ];

        // Nobody has an account before they have agreed to the terms of use. One that was deleted, and is kept for a ban,
        // stays deleted until then too.
        if (User::query()->where('discord_id', $profile['discord_id'])->whereNull('closed_at')->doesntExist()) {
            $signIn->wait($request, $profile);

            return to_route('agree');
        }

        return $signIn->onwards($signIn->enter($request, $profile));
    }

    public function destroy(Request $request, SignIn $signIn): RedirectResponse
    {
        $signIn->leave($request);

        return to_route('home');
    }

    /**
     * The terms of use changed while they chose a channel at Discord. They choose again once they have agreed.
     */
    private function agreeFirst(Request $request, ChannelPicker $picker): RedirectResponse
    {
        $page = $picker->take($request) === ChannelPurpose::Log ? 'admin.discord' : 'account';
        $request->session()->put('url.intended', route($page));

        return to_route('agree');
    }

    /**
     * Somebody who is signed in was here to do it once more, for the admin pages. They go to their account: the page
     * that asked for it would send them to Discord again at once.
     */
    private function notSignedIn(Request $request, string $why): RedirectResponse
    {
        if ($request->user() === null) {
            return to_route('sign-in')->with('error', $why);
        }

        $request->session()->forget('url.intended');

        return to_route('account')->with('error', $why);
    }

    private static function isConfigured(): bool
    {
        return filled(config('services.discord.client_id')) && filled(config('services.discord.client_secret'));
    }
}
