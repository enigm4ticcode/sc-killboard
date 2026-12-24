<?php

namespace App\Services\Kills;

use App\Enums\AuditAction;
use App\Enums\BanLength;
use App\Enums\HoldDelay;
use App\Models\HeldKill;
use App\Models\Kill;
use App\Models\Player;
use App\Models\Protection;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Board;
use App\Services\Discord\KillAnnouncer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Players whose kills and losses appear later, because others would use the board to find them while they play. An
 * admin protects an account for some time and chooses the delay.
 *
 * Whether a kill is held, the database says with every question (Kill::held()): it is back the moment its delay or the
 * protection is over, whether or not anything here runs. This keeps the list of what has to happen besides: the pages
 * that are kept are made anew when a kill leaves the board or comes back, and Discord gets a kill when it is back.
 */
class Protections
{
    private const int AT_ONCE = 200;

    public function __construct(
        private readonly Board $board,
        private readonly KillAnnouncer $announcer,
        private readonly AuditLog $log,
    ) {}

    /**
     * Protects an account from now on, or changes the delay and the end of its protection.
     */
    public function put(User $user, HoldDelay $delay, BanLength $length): void
    {
        Protection::query()->updateOrCreate(['user_id' => $user->id], ['delay' => $delay, 'ends_at' => $length->until()]);
        $this->log->record(AuditAction::AccountProtected, $user->id, ['delay' => $delay->value, 'length' => $length->value]);
        $this->follow();
    }

    /**
     * Ends a protection before its time. Everything that was held for it is back at once.
     */
    public function end(User $user): void
    {
        if ($user->protection()->current()->exists()) {
            $this->log->record(AuditAction::AccountUnprotected, $user->id);
        }

        $user->protection()->delete();
        $this->follow();
    }

    /**
     * Notes which of the kills that were just reported are held.
     *
     * @param  list<int>  $killIds
     * @param  list<int>  $news  those that this account's channels in Discord should get
     * @return list<int> the news that can be told now
     */
    public function keepBack(User $user, array $killIds, array $news): array
    {
        $held = $this->heldOf($killIds);

        foreach ($held as $id) {
            in_array($id, $news, true)
                ? HeldKill::query()->updateOrCreate(['kill_id' => $id], ['user_id' => $user->id])
                : HeldKill::query()->firstOrCreate(['kill_id' => $id]);
        }

        return array_values(array_diff($news, $held));
    }

    /**
     * @param  list<int>  $killIds
     * @return list<int> those that are held now
     */
    public function heldOf(array $killIds): array
    {
        return $killIds === [] ? [] : Kill::query()->isKill()->held()->whereKey($killIds)->pluck('id')->all();
    }

    /**
     * When this kill is on the board, or null when nothing holds it.
     */
    public function heldUntil(Kill $kill): ?CarbonImmutable
    {
        return Protection::query()->current()
            ->whereIn('user_id', Player::query()->whereKey(array_filter([$kill->killer_id, $kill->victim_id]))->select('user_id'))
            ->get()
            ->map(fn (Protection $protection): CarbonImmutable => $kill->destroyed_at->toImmutable()
                ->addMinutes($protection->delay->minutes())->min($protection->ends_at))
            ->filter(fn (CarbonImmutable $until): bool => $until->isFuture())
            ->sort()->last();
    }

    public function hasWork(): bool
    {
        return Protection::query()->exists() || HeldKill::query()->exists();
    }

    /**
     * Does what is left to do for the kills that are held since the last time, and for those that no longer are.
     */
    public function follow(): void
    {
        $this->noteNew();

        while ($this->release()->count() === self::AT_ONCE) {
            // The rest of a long list.
        }

        Protection::query()->where('ends_at', '<=', now())->delete();
    }

    /**
     * Kills that were on the board until now: a protection has begun or its delay is longer, or the account has got
     * another pilot.
     */
    private function noteNew(): void
    {
        $pilots = Player::query()->whereIn('user_id', Protection::query()->current()->select('user_id'))->pluck('id');

        if ($pilots->isEmpty()) {
            return;
        }

        $kills = Kill::query()->isKill()->held()
            ->where(fn (Builder $kills) => $kills->whereIn('killer_id', $pilots)->orWhereIn('victim_id', $pilots))
            ->whereNotIn('id', HeldKill::query()->select('kill_id'))
            ->get();

        if ($kills->isNotEmpty()) {
            HeldKill::query()->insertOrIgnore($kills->map(fn (Kill $kill): array => ['kill_id' => $kill->id])->all());
            $this->board->refreshHeld($kills);
        }
    }

    /**
     * @return Collection<int, HeldKill> what was released
     */
    private function release(): Collection
    {
        // All of it or nothing: a kill whose message is not in the queue stays on the list.
        $ended = DB::transaction(function (): Collection {
            $ended = HeldKill::query()->whereHas('kill', fn (Builder $kills) => $kills->notHeld())->with(['kill', 'user'])
                ->orderBy('id')->limit(self::AT_ONCE)->lockForUpdate()->get();
            HeldKill::query()->whereKey($ended->modelKeys())->delete();

            $ended->whereNotNull('user')->groupBy('user_id')->each(fn (Collection $news) => $this->announcer->announce(
                $news->first()->user, $news->sortBy('kill.destroyed_at')->pluck('kill_id')->values()->all(),
            ));

            return $ended;
        });

        if ($ended->isNotEmpty()) {
            $this->board->refreshHeld($ended->pluck('kill'));
        }

        return $ended;
    }
}
