<?php

namespace App\Services\Kills;

use App\Models\Kill;
use App\Models\Player;
use App\Models\PlayerGameId;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Who is who: pilots by name, the account a pilot belongs to, and the numbers the game uses for pilots.
 */
class Pilots
{
    /** Pilots an account can have without showing that they are its own, so that nobody claims them all. */
    private const int UNPROVEN_PILOTS = 5;

    public function find(string $name): ?Player
    {
        return Player::findByName($name) ?? Player::query()->where('removed_key', Player::removedKey($name))->first();
    }

    public function findOrCreate(string $name): Player
    {
        $player = $this->find($name);

        if ($player !== null) {
            return $player;
        }

        try {
            return Player::query()->withSavepointIfNeeded(fn (): Player => Player::query()->create(['name' => $name]));
        } catch (UniqueConstraintViolationException $exception) {
            // Another request saw this pilot at the same moment.
            return Player::findByName($name) ?? throw $exception;
        }
    }

    /**
     * The pilot this account reports as. A pilot nobody has claimed becomes theirs.
     *
     * @throws PilotNameTaken
     */
    public function claim(User $user, string $name): Player
    {
        $player = $this->find($name);

        if ($player?->user_id === null) {
            // Looked at first, so that names which are refused leave no pilots behind.
            if ($user->players()->whereNull('verified_at')->count() >= self::UNPROVEN_PILOTS) {
                throw PilotNameTaken::byTooMany($player->name ?? $name);
            }

            $player ??= $this->findOrCreate($name);

            Player::query()->whereKey($player->id)->whereNull('user_id')->update(['user_id' => $user->id]);
            $player->refresh();
        }

        if ($player->user_id !== $user->id) {
            throw PilotNameTaken::byAnother($player->name);
        }

        return $player;
    }

    /**
     * Gives a pilot to the account that proved it on the RSI profile, whoever had it before.
     */
    public function award(User $user, string $name): Player
    {
        $player = $this->findOrCreate($name);

        if ($player->user_id !== null && $player->user_id !== $user->id) {
            // The other account's app supplied these numbers, and with them its own losses. The real owner's app will
            // supply its own.
            $this->forgetNumbers($player);
        }

        $player->update(['user_id' => $user->id, 'verified_at' => now()]);

        return $player;
    }

    /**
     * Takes this pilot's name off the ships it lost and forgets its numbers. The ships are found by the pilot, not
     * by the numbers: a pilot can have had other numbers before. A name that was right comes back with the next
     * report that names the pilot.
     */
    public function forgetNumbers(Player $player): void
    {
        $player->losses()->update(['victim_id' => null]);
        $player->gameIds()->delete();
    }

    public function byGameId(string $environment, string $gameId): ?Player
    {
        return $this->number($environment, $gameId)?->player;
    }

    public function number(string $environment, string $gameId): ?PlayerGameId
    {
        return PlayerGameId::query()
            ->with('player')
            ->where('environment', $environment)
            ->where('game_id', $gameId)
            ->first();
    }

    /**
     * Remembers which pilot a number stands for, and names the victims that were known only by that number.
     * What the pilot's own app says is confirmed and replaces what was learned from somebody else's log;
     * what was learned never replaces anything. A pilot has one confirmed number on each server, the latest.
     *
     * @return list<int> the pilots whose lost ships changed by this: the pilot, and whoever a ship was listed under
     *                   before. Nobody when no kill got its victim's name
     */
    public function learn(string $environment, string $gameId, Player $player, bool $confirmed): array
    {
        $known = PlayerGameId::query()->with('player')->firstOrCreate(
            ['environment' => $environment, 'game_id' => $gameId],
            ['player_id' => $player->id, 'confirmed_at' => $confirmed ? now() : null],
        );

        if ($confirmed && $this->mayReplace($known, $player)) {
            $isNew = $known->confirmed_at === null || $known->player_id !== $player->id;
            $known->update(['player_id' => $player->id, 'confirmed_at' => $isNew ? now() : $known->confirmed_at]);
        }

        if ($known->player_id !== $player->id) {
            return [];
        }

        if ($confirmed) {
            $player->gameIds()->where('environment', $environment)->whereKeyNot($known->id)->whereNotNull('confirmed_at')->delete();
        }

        $kills = Kill::query()
            ->where('environment', $environment)
            ->where('victim_game_id', $gameId)
            ->where(function (Builder $query) use ($confirmed, $player): void {
                $query->whereNull('victim_id');

                if ($confirmed) {
                    $query->orWhere('victim_id', '!=', $player->id);
                }
            });

        // Read before the ships get the new name: afterwards nothing says whose they were.
        $victims = (clone $kills)->distinct()->pluck('victim_id');

        if ($victims->isEmpty()) {
            return [];
        }

        $kills->update(['victim_id' => $player->id]);

        return [$player->id, ...$victims->filter()->values()->all()];
    }

    /**
     * A number another account's app confirmed stays theirs, unless only this pilot is verified. The same
     * account may move its number to a new name: that is a renamed pilot.
     */
    private function mayReplace(PlayerGameId $known, Player $player): bool
    {
        if ($known->confirmed_at === null || $known->player_id === $player->id) {
            return true;
        }

        $holder = $known->player;

        return $holder->user_id === null
            || $holder->user_id === $player->user_id
            || ($player->verified_at !== null && $holder->verified_at === null);
    }
}
