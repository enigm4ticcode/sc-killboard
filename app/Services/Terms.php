<?php

namespace App\Services;

use App\Enums\AgreedIn;
use App\Models\TermsAgreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who has agreed to the terms of use (lang/en/terms.php). Nobody uses an account, and no kill is taken from an app,
 * before the account has agreed to the version that applies now: App\Http\Middleware\AsksForAgreement for the site,
 * Api\KillReportController for the app.
 */
final class Terms
{
    /**
     * The date of the terms everybody has to agree to, such as "2026-12-23". Written like this, a later one is greater.
     */
    public static function version(): string
    {
        return (string) config('killboard.terms_version');
    }

    public static function areAgreedBy(User $user): bool
    {
        return $user->terms_version !== null && $user->terms_version >= self::version();
    }

    /**
     * Writes down that somebody agreed to the terms that apply now. Once for the site and once for the app: whoever
     * presses twice, or connects a second PC, has said nothing new.
     */
    public static function agree(User $user, AgreedIn $where, ?string $appVersion = null): void
    {
        DB::transaction(function () use ($user, $where, $appVersion): void {
            $user->lockAndRefresh();

            TermsAgreement::query()->firstOrCreate(
                ['user_id' => $user->id, 'version' => self::version(), 'given_in' => $where, 'account_deleted_at' => null],
                [
                    'account_code' => $user->limitKey(),
                    'app_version' => $appVersion,
                    'locale' => app()->getLocale(),
                    'agreed_at' => now(),
                ],
            );

            $user->forceFill(['terms_version' => self::version()])->save();
        });
    }

    /**
     * For an account that is being deleted. What it agreed to stays for a while as the proof of it. Somebody who comes
     * back is asked again.
     */
    public static function closeAccount(User $user): void
    {
        TermsAgreement::query()->whereBelongsTo($user)->whereNull('account_deleted_at')->update(['account_deleted_at' => now()]);
        $user->forceFill(['terms_version' => null]);
    }

    /**
     * Deletes the proofs of accounts that were deleted long ago.
     */
    public static function forget(): void
    {
        TermsAgreement::query()->where('account_deleted_at', '<', now()->subYears(TermsAgreement::KEEP_YEARS))->delete();
    }
}
