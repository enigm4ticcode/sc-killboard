<?php

namespace App\Services\Kills;

use App\Enums\ReporterRole;
use App\Models\Ban;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bans: which account, which of its pilots, and from when to when. A banned person can neither add a kill nor confirm
 * one, and a second account does not help: the pilot is banned along with the account.
 *
 * Whose pilot it is, is not always known. Anybody can report under a name that nobody has claimed, or with a number
 * they have read in their own log. A ban must not shut out somebody who was wronged like that before. So a pilot counts
 * as the banned one when the name and the number are both the same. When only one of them is, whoever reports has to
 * show on the RSI profile that the pilot is theirs, and the app keeps the kills until then. Somebody who has shown it
 * can go on, unless the banned account had shown the same. The log tells the admins about them (KillIngestor), because
 * it can be the banned person under a new name.
 *
 * The kills of a banned pilot are hidden while the ban lasts, whoever reported them (Kill::notHidden()). What others
 * report about the pilot is stored all the same, because they did nothing wrong, and is there when the ban is over.
 */
class Bans
{
    public function __construct(private readonly Pilots $pilots) {}

    /**
     * What is known when this account reports as this pilot.
     */
    public function behind(User $user, string $environment, string $pilot, string $gameId): BansBehindReport
    {
        $player = $this->pilots->find($pilot);
        $person = $user->limitKey();
        $servers = in_array($environment, Kill::REAL_SERVERS, true) ? Kill::REAL_SERVERS : [$environment];

        $bans = Ban::query()->where('user_id', $user->id)->orWhere('person', $person)->orWhere('game_id', $gameId)
            ->when($player !== null, fn ($bans) => $bans->orWhere('player_id', $player?->id))
            ->get();

        [$theirs, $others] = $bans->partition(fn (Ban $ban): bool => $ban->user_id === $user->id || $ban->person === $person
            || ($ban->player_id !== null && $ban->player_id === $player?->id && $ban->game_id === $gameId));
        [$sameName, $sameNumber] = $others->partition(fn (Ban $ban): bool => $ban->player_id !== null && $ban->player_id === $player?->id);

        return new BansBehindReport(
            // Spelled as on the board, like the answer about every other pilot that belongs to somebody else.
            pilot: $player === null || $player->removed_key !== null ? $pilot : $player->name,
            theirs: $theirs->values(),
            sameName: $sameName->values(),
            sameNumber: $sameNumber->whereIn('environment', $servers)->values(),
            hasProof: $player !== null && $player->user_id === $user->id && $player->verified_at !== null,
        );
    }

    /**
     * Whether the pilot stays with a banned account although somebody else has shown the RSI profile to be theirs: the
     * banned account had shown the same, so it is the same person.
     */
    public function holds(Player $player, User $user): bool
    {
        return Ban::query()->current()->where('player_id', $player->id)->where('is_proven', true)->where('user_id', '!=', $user->id)->exists();
    }

    /**
     * The account whose ban this pilot is under, or null.
     */
    public function accountBehind(Player $player): ?int
    {
        return Ban::query()->current()->where('player_id', $player->id)->value('user_id');
    }

    /**
     * The pilots whose kills are hidden because of the ban this account has now.
     *
     * @return list<int>
     */
    public function pilotsHeld(User $user): array
    {
        return Ban::query()->current()->where('user_id', $user->id)->whereNotNull('player_id')->distinct()->pluck('player_id')->all();
    }

    /**
     * Begins a ban, or changes the end of the one that lasts.
     */
    public function put(User $user, ?CarbonInterface $until): void
    {
        DB::transaction(function () use ($user, $until): void {
            $user->lockAndRefresh();
            $began = $user->isBanned() ? $user->banned_at : now();
            $user->forceFill(['banned_at' => $began, 'banned_until' => $until, 'admin_role' => null])->save();
            $current = Ban::query()->current()->where('user_id', $user->id);

            if ($current->exists()) {
                $current->update(['ends_at' => $until]);

                return;
            }

            $ban = ['user_id' => $user->id, 'person' => $user->limitKey(), 'began_at' => $began, 'ends_at' => $until];
            Ban::query()->create($ban);

            foreach ($this->pilotsOf($user) as $player) {
                // A pilot whose number is not known is held by name alone. Only numbers that the pilot's own app has
                // sent: one that was read in somebody's log could be anybody's.
                $numbers = $player->gameIds->whereNotNull('confirmed_at')->map->only(['environment', 'game_id'])->all() ?: [[]];

                foreach ($numbers as $number) {
                    Ban::query()->create([...$ban, ...$number, 'player_id' => $player->id, 'is_proven' => $player->verified_at !== null]);
                }
            }
        });
    }

    /**
     * The pilots of an account, and those that were taken off the board at their wish: nobody has them until the app
     * reports the next kill, and they are still the person's.
     *
     * @return Collection<int, Player>
     */
    private function pilotsOf(User $user): Collection
    {
        return Player::query()->with('gameIds')
            ->where('user_id', $user->id)
            ->orWhere(fn (Builder $players) => $players->whereNull('user_id')->whereNotNull('removed_key')
                ->whereIn('id', $user->killReports()->where('role', ReporterRole::Killer)->select('killer_id')))
            ->get();
    }

    /**
     * Takes the ban back that lasts, and what happened during it counts when it is reported from now on. A number that
     * another account's verified pilot has reported with in the meantime stays with that pilot. The log has it
     * (KillIngestor), and an admin can give it back (Moderation::release).
     */
    public function takeBack(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->lockAndRefresh();
            $user->forceFill(['banned_at' => null, 'banned_until' => null])->save();
            Ban::query()->current()->where('user_id', $user->id)->delete();
        });
    }

    /**
     * Lets go of a pilot that turned out to be somebody else's. The account stays banned.
     */
    public function letGo(Player $player): void
    {
        Ban::query()->where('player_id', $player->id)->delete();
    }

    /**
     * Forgets bans that are over: the accounts at once, and what they held when every kill from that time is too old
     * to be reported.
     */
    public function forget(): void
    {
        User::query()->where('banned_until', '<=', now())->whereNull('closed_at')->update(['banned_at' => null, 'banned_until' => null]);
        Ban::query()->where('ends_at', '<', now()->subDays((int) config('killboard.ingest.max_age_days') + 1))->delete();
    }
}
