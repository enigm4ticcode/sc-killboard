<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * Sign-in with Discord. Only the public profile is asked for: no email, no servers.
 */
class DiscordSignInController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        if ($request->user() !== null) {
            return $this->signedIn($request->user());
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

    public function callback(Request $request): RedirectResponse
    {
        if ($request->query('error') === 'access_denied') {
            return to_route('sign-in')->with('error', 'sign_in.cancelled');
        }

        if (! self::isConfigured() || $request->has('error')) {
            return to_route('sign-in')->with('error', 'sign_in.failed');
        }

        try {
            $profile = Socialite::driver('discord')->user();
        } catch (Throwable $exception) {
            Log::warning('Discord sign-in failed', ['exception' => $exception->getMessage()]);

            return to_route('sign-in')->with('error', 'sign_in.failed');
        }

        $discordId = (string) $profile->getId();

        if (User::query()->where('discord_id', $discordId)->whereNotNull('banned_at')->exists()) {
            return to_route('sign-in')->with('error', 'sign_in.banned');
        }

        $user = User::query()->updateOrCreate(
            ['discord_id' => $discordId],
            [
                'name' => Str::limit(($profile->getRaw()['global_name'] ?? null) ?: $profile->getName(), 64, ''),
                'avatar' => $profile->getAvatar(),
            ],
        );

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return $this->signedIn($user);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('home');
    }

    /**
     * Back to the page that asked for the sign-in. Without one, a person who has no app yet gets the page
     * that helps with it.
     */
    private function signedIn(User $user): RedirectResponse
    {
        return redirect()->intended(route($user->tokens()->exists() ? 'account' : 'app'));
    }

    private static function isConfigured(): bool
    {
        return filled(config('services.discord.client_id')) && filled(config('services.discord.client_secret'));
    }
}
