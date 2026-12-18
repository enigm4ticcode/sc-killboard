<?php

namespace App\Models;

use App\Enums\KillStanding;
use Database\Factories\KillFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One destroyed ship: a kill, because the game credited a player other than the owner, whatever the reason says.
 * Ships the game credits to their own owner are not recorded (KillIngestor).
 *
 * "standing" says whether the kill counts in the rankings and totals. Every kill is listed, except one that the
 * credited pilot caused from the ship's own controls (KillStanding::AtControls): whatever shows or counts kills asks
 * for those onTheBoard().
 */
#[Fillable([
    'environment', 'vehicle_id', 'destroyed_at', 'ship_id', 'killer_id', 'killer_ship_id', 'victim_id',
    'victim_game_id', 'reason', 'system', 'place', 'place_code', 'place_source', 'game_version', 'reports_count',
    'standing',
])]
class Kill extends Model
{
    /** @use HasFactory<KillFactory> */
    use HasFactory;

    public const LIVE = 'LIVE';

    /** Servers where a lost ship is really lost: the live one and the channel its hotfixes are tried on. */
    public const REAL_SERVERS = [self::LIVE, 'HOTFIX'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    /** @var array<string, mixed> */
    protected $attributes = ['standing' => KillStanding::Unconfirmed->value];

    protected function casts(): array
    {
        return [
            'destroyed_at' => 'datetime',
            'reports_count' => 'integer',
            'standing' => KillStanding::class,
        ];
    }

    /**
     * Kills that are on the board: all but those the credited pilot caused from the ship's own controls, which are no
     * kills and are shown nowhere.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeOnTheBoard(Builder $query): void
    {
        $query->where('standing', '!=', KillStanding::AtControls);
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
     * Kills that count in the rankings and totals: on a live server, sent by the killer's app and by the victim's app,
     * and not one too many (App\Services\Kills\Standings).
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeCounted(Builder $query): void
    {
        $query->live()->where('standing', KillStanding::Counted);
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
