<?php

namespace App\Services\Kills;

use App\Models\User;
use Illuminate\Cache\RateLimiter;

/**
 * How many kills one person can report in a day: far above what anybody can see, and low enough that nobody fills the
 * board. It goes by the Discord account, so that deleting the account here and signing in again does not start the
 * count afresh. The key does not show which Discord account it stands for, and it is gone after a day.
 */
class DailyLimit
{
    private const int DAY = 86400;

    public function __construct(private readonly RateLimiter $counter) {}

    public function isReached(User $user): bool
    {
        return $this->counter->tooManyAttempts(self::key($user), (int) config('killboard.ingest.max_per_day'));
    }

    public function count(User $user, int $kills): void
    {
        if ($kills > 0) {
            $this->counter->increment(self::key($user), self::DAY, $kills);
        }
    }

    private static function key(User $user): string
    {
        return 'kills-today:'.hash_hmac('sha256', (string) $user->discord_id, (string) config('app.key'));
    }
}
