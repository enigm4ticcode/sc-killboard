<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The number the game uses for a player in one environment (LIVE, PTU, ...). Game.log names the owner of
 * a destroyed ship only by this number, so it is how a victim gets a name. "confirmed_at" is when the player's
 * own app first reported the pair; without it the pair was learned from a kill that named the player as the killer.
 */
#[Fillable(['environment', 'game_id', 'player_id', 'confirmed_at'])]
class PlayerGameId extends Model
{
    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Player, $this>
     */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }
}
