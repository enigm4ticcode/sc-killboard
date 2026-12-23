<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Http\Middleware\OnlyAdmins;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Discord\ChannelPicker;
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
 *
 * Discord sends people back to one address only, so whoever chose a channel for the site's messages comes back here too
 * and is passed on (App\Services\Discord\ChannelPicker).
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

    public function callback(Request $request, ChannelPicker $picker, ChosenChannelController $channels, AuditLog $log): RedirectResponse
    {
        if ($picker->isAnswer($request)) {
            return $channels($request);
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

        $discordId = (string) $profile->getId();

        $user = User::query()->updateOrCreate(
            ['discord_id' => $discordId],
            [
                'name' => Str::limit(($profile->getRaw()['global_name'] ?? null) ?: $profile->getName(), 64, ''),
                'avatar' => $profile->getAvatar(),
            ],
        );

        if ($user->closed_at !== null) {
            // Kept for a ban, and now its owner is back.
            $user->forceFill(['closed_at' => null])->save();
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();
        $request->session()->put(OnlyAdmins::SIGNED_IN_AT, now()->getTimestamp());

        if ($user->wasRecentlyCreated) {
            $log->record(AuditAction::AccountCreated, $user->id);
        } elseif ($user->admin_role !== null) {
            $log->record(AuditAction::AdminSignedIn, $user->id, ['role' => $user->admin_role->value]);
        }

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
