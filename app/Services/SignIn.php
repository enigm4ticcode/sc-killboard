<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Http\Middleware\OnlyAdmins;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * What happens between Discord's answer and an account. Somebody new gets their account only once they have agreed to the
 * terms of use. Until then what Discord said about them is in their session and nowhere else, for a quarter of an hour.
 */
class SignIn
{
    private const string WAITING = 'waiting_sign_in';

    private const int MINUTES = 15;

    public function __construct(private AuditLog $log) {}

    /**
     * @param  array{discord_id: string, name: string, avatar: string|null}  $profile
     */
    public function wait(Request $request, array $profile): void
    {
        // Somebody signed in who chose another account at Discord means that one.
        if (Auth::check()) {
            Auth::logout();
        }

        // From here on the session is worth an account, so nobody who knew its number before may use it.
        $request->session()->regenerate(destroy: true);
        $request->session()->put(self::WAITING, [...$profile, 'until' => now()->addMinutes(self::MINUTES)->getTimestamp()]);
    }

    /**
     * Who has come from Discord and still has to agree.
     *
     * @return array{discord_id: string, name: string, avatar: string|null}|null
     */
    public function waiting(Request $request): ?array
    {
        $waiting = $request->session()->get(self::WAITING);

        if ($waiting === null) {
            return null;
        }

        if ($waiting['until'] <= now()->getTimestamp()) {
            $request->session()->forget(self::WAITING);

            return null;
        }

        return ['discord_id' => $waiting['discord_id'], 'name' => $waiting['name'], 'avatar' => $waiting['avatar']];
    }

    /**
     * Signs somebody in, and makes their account if they have none.
     *
     * @param  array{discord_id: string, name: string, avatar: string|null}  $profile
     */
    public function enter(Request $request, array $profile): User
    {
        $user = User::query()->updateOrCreate(
            ['discord_id' => $profile['discord_id']],
            ['name' => $profile['name'], 'avatar' => $profile['avatar']],
        );

        if ($user->closed_at !== null) {
            // Kept for a ban, and now its owner is back.
            $user->forceFill(['closed_at' => null])->save();
        }

        Auth::login($user, remember: true);
        $request->session()->forget(self::WAITING);
        $request->session()->regenerate();
        $request->session()->put(OnlyAdmins::SIGNED_IN_AT, now()->getTimestamp());

        if ($user->wasRecentlyCreated) {
            $this->log->record(AuditAction::AccountCreated, $user->id);
        } elseif ($user->admin_role !== null) {
            $this->log->record(AuditAction::AdminSignedIn, $user->id, ['role' => $user->admin_role->value]);
        }

        return $user;
    }

    /**
     * Back to the page that asked for the sign-in. Without one, a person who has no app yet gets the page that helps
     * with it.
     */
    public function onwards(User $user): RedirectResponse
    {
        return redirect()->intended(route($user->tokens()->exists() ? 'account' : 'app'));
    }

    public function leave(Request $request): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }
}
