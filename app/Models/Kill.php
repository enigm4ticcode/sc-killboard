<?php

namespace App\Models;

use Database\Factories\KillFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One destroyed ship: a kill, because the game credited a player other than the owner, whatever the reason says.
 * Ships the game credits to their own owner are no longer recorded (KillIngestor); is_own_loss marked those.
 */
#[Fillable([
    'environment', 'vehicle_id', 'destroyed_at', 'ship_id', 'killer_id', 'killer_ship_id', 'victim_id',
    'victim_game_id', 'is_own_loss', 'reason', 'system', 'place', 'place_code', 'place_source', 'game_version',
    'reports_count',
])]
class Kill extends Model
{
    /** @use HasFactory<KillFactory> */
    use HasFactory;

    public const LIVE = 'LIVE';

    /** Servers where a lost ship is really lost: the live one and the channel its hotfixes are tried on. */
    public const REAL_SERVERS = [self::LIVE, 'HOTFIX'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'destroyed_at' => 'datetime',
            'is_own_loss' => 'boolean',
            'reports_count' => 'integer',
        ];
    }

    /**
     * Kills by another player, without ships their owners destroyed themselves.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeByPlayers(Builder $query): void
    {
        $query->where('is_own_loss', false);
    }

    /**
     * Only the live servers. Ships cost nothing on test servers, so those kills stay out of the rankings.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('environment', self::REAL_SERVERS);
    }

    /**
     * @return BelongsTo<Ship, $this>
     */
    public function ship(): BelongsTo
    {
        return $this->belongsTo(Ship::class);
    }

    /**
     * @return BelongsTo<Ship, $this>
     */
    public function killerShip(): BelongsTo
    {
        return $this->belongsTo(Ship::class, 'killer_ship_id');
    }

    /**
     * @return BelongsTo<Player, $this>
     */
    public function killer(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'killer_id');
    }

    /**
     * @return BelongsTo<Player, $this>
     */
    public function victim(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'victim_id');
    }

    /**
     * @return HasMany<KillReport, $this>
     */
    public function reports(): HasMany
    {
        return $this->hasMany(KillReport::class);
    }
}
