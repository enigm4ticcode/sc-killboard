<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What a ban holds: one row for the account, and one more for each of its pilots with the number the game has for them
 * on a server. They are written when the ban begins, and stay as they are whoever gets the pilot or the number later
 * and even when the account is deleted. "person" stands for whoever was banned (User::limitKey), so that a new account of
 * theirs is known too. "is_proven" is a pilot the account had shown to be its own on the RSI profile.
 * "is_taken_over" is one that another account has shown to be its own since the ban began. It is kept here and not read
 * from the pilot, because it stays true when that account is deleted or the pilot is taken off the board.
 *
 * Numbers and no foreign keys, so that a row outlives what it is about. It is deleted when no kill from the time of the
 * ban can be reported any more (App\Services\Kills\Bans).
 */
#[Fillable(['user_id', 'person', 'player_id', 'is_proven', 'is_taken_over', 'environment', 'game_id', 'began_at', 'ends_at'])]
class Ban extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['is_proven' => 'boolean', 'is_taken_over' => 'boolean', 'began_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function isCurrent(): bool
    {
        return $this->ends_at === null || $this->ends_at->isFuture();
    }

    public function covers(CarbonInterface $moment): bool
    {
        return $moment->greaterThanOrEqualTo($this->began_at) && ($this->ends_at === null || $moment->lessThan($this->ends_at));
    }

    /**
     * @param  Builder<Ban>  $bans
     */
    #[Scope]
    protected function current(Builder $bans): void
    {
        $bans->where(fn (Builder $bans) => $bans->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }
}
