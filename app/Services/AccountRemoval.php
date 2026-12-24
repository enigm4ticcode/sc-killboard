<?php

namespace App\Services;

use App\Models\AppLink;
use App\Models\User;
use App\Services\Discord\Channels;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Deletes an account: at its owner's wish, or because the app knows from Windows that they are a child under 13.
 *
 * The kills stay: they are part of other people's history. The reports of the account only keep a random number in
 * common, so that false ones can still be removed together.
 *
 * While a ban lasts, the number at Discord and the pilots have to stay as well, or the ban would be over with a new
 * sign-in. Everything else about the person goes at once, and the rest when the ban is over (routes/console.php).
 */
class AccountRemoval
{
    public function __construct(private readonly Channels $channels) {}

    public function remove(User $user): void
    {
        DB::transaction(function () use ($user): void {
            // A ban may have begun since the account was read.
            $user->lockAndRefresh();
            $user->tokens()->delete();
            $this->channels->removeAllOf($user);
            $user->feedback()->delete();
            $user->protection()->first()?->delete();
            Terms::closeAccount($user);
            AppLink::query()->whereBelongsTo($user)->delete();
            DB::table(config('session.table'))->where('user_id', $user->id)->delete();

            if ($user->isBanned()) {
                $user->forceFill([
                    'name' => 'Deleted account',
                    'avatar' => null,
                    'rsi_code' => null,
                    'remember_token' => Str::random(60),
                    'closed_at' => now(),
                ])->save();

                return;
            }

            $user->players()->update(['user_id' => null, 'verified_at' => null]);
            $user->killReports()->update(['user_id' => null, 'former_account' => (string) Str::uuid()]);
            $user->delete();
            // Once more if the database ends it because somebody is taking over one of the channels at this moment.
        }, attempts: 3);
    }

    /**
     * Deletes what was kept of accounts for a ban that is over or was taken back.
     */
    public function finish(): void
    {
        User::query()->whereNotNull('closed_at')
            ->where(fn (Builder $users) => $users->whereNull('banned_at')->orWhere('banned_until', '<=', now()))
            ->eachById($this->remove(...));
    }
}
