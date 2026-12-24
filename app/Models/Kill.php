<?php

namespace App\Models;

use App\Enums\HoldDelay;
use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use Database\Factories\KillFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * One destroyed ship: a kill, because the game credited a player other than the owner, whatever the reason says.
 * Ships the game credits to their own owner are not recorded (KillIngestor).
 *
 * "standing" says whether both sides sent the kill, and with that which leaderboard it is on. Every kill is listed and
 * is in the totals, with three exceptions: one that the credited pilot caused from the ship's own controls
 * (KillStanding::AtControls), the kills of a pilot who is banned, for as long as the ban lasts, and the newest kills
 * with a protected player, for as long as they are held(). Whatever shows or counts kills asks for those onTheBoard().
 *
 * A kill that is one too many (App\Services\Kills\Standings) is suspicious: it is on neither leaderboard, and pages
 * say so. Of a confirmed kill the standing itself says that. "suspicion" says it of an unconfirmed one, in the same
 * words, and means nothing in any other.
 */
#[Fillable([
    'environment', 'vehicle_id', 'destroyed_at', 'ship_id', 'killer_id', 'killer_ship_id', 'victim_id',
    'victim_game_id', 'reason', 'system', 'place', 'place_code', 'place_source', 'game_version', 'reports_count',
    'standing', 'suspicion',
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
            'suspicion' => KillStanding::class,
        ];
    }

    /**
     * Kills that are on the board.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeOnTheBoard(Builder $query): void
    {
        $query->isKill()->notHidden();
    }

    /**
     * All but the ships the credited pilot blew up from their own controls, which are no kills and are shown nowhere.
     * With those that are hidden: for judging the kills of a pilot, and for the admins.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeIsKill(Builder $query): void
    {
        $query->where('standing', '!=', KillStanding::AtControls);
    }

    /**
     * Without the kills of pilots who are banned now, and without those that are held. Nothing is written in a kill for that: the bans are looked up
     * with every question, so the kills are back the moment a ban ends, however it ends. The same goes for protections.
     *
     * When another account has shown since that the pilot is its own, the pilot's kills are no longer those of the
     * banned person, except the ones the banned account itself has reported as this pilot.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeNotHidden(Builder $query): void
    {
        $query->notHeld()->whereNotExists(fn (QueryBuilder $bans) => $bans->from('bans')
            ->whereColumn('bans.player_id', 'kills.killer_id')
            ->where(fn (QueryBuilder $bans) => $bans->whereNull('bans.ends_at')->orWhere('bans.ends_at', '>', now()))
            ->where(fn (QueryBuilder $bans) => $bans->where('bans.is_taken_over', false)
                ->orWhereExists(fn (QueryBuilder $reports) => $reports->from('kill_reports')
                    ->whereColumn('kill_reports.kill_id', 'kills.id')->whereColumn('kill_reports.user_id', 'bans.user_id')
                    ->whereColumn('kill_reports.killer_id', 'kills.killer_id')->where('kill_reports.role', ReporterRole::Killer->value))));
    }

    /**
     * The kills that appear later, because the killer or the victim is a pilot of an account that is protected now
     * (App\Models\Protection) and the kill is younger than the delay chosen for it.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeHeld(Builder $query): void
    {
        $query->where('kills.destroyed_at', '>', $this->heldSince(HoldDelay::longest()))->whereExists($this->protections(...));
    }

    /**
     * All others. The time comes first: nearly every kill is older than any delay, and nothing is looked up for those.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeNotHeld(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('kills.destroyed_at', '<=', $this->heldSince(HoldDelay::longest()))->orWhereNotExists($this->protections(...)));
    }

    private function protections(QueryBuilder $protections): void
    {
        $protections->from('protections')->join('players', 'players.user_id', '=', 'protections.user_id')
            ->where(fn (QueryBuilder $pilots) => $pilots
                ->whereColumn('players.id', 'kills.killer_id')->orWhereColumn('players.id', 'kills.victim_id'))
            ->where('protections.ends_at', '>', now())
            ->where(function (QueryBuilder $delays): void {
                foreach (HoldDelay::cases() as $delay) {
                    $delays->orWhere(fn (QueryBuilder $held) => $held
                        ->where('protections.delay', $delay->value)->where('kills.destroyed_at', '>', $this->heldSince($delay)));
                }
            });
    }

    /**
     * As the database has it. Passing the time itself would drop its milliseconds.
     */
    private function heldSince(HoldDelay $delay): string
    {
        return (string) $this->fromDateTime($delay->since());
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
     * The kills of the leaderboard of confirmed kills, and what a page means by a number of confirmed kills: on a live
     * server, sent by the killer's app and by the victim's app, and not suspicious.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeCounted(Builder $query): void
    {
        $query->live()->where('standing', KillStanding::Counted)->notHidden();
    }

    /**
     * The kills of the leaderboard of unconfirmed kills: on a live server, sent by one side alone so far, and not
     * suspicious.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeUnconfirmed(Builder $query): void
    {
        $query->live()->where('standing', KillStanding::Unconfirmed)->whereNull('suspicion')->notHidden();
    }

    /**
     * What isSuspicious() says of one kill, asked of the database.
     *
     * @param  Builder<Kill>  $query
     */
    public function scopeSuspicious(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereIn('standing', [KillStanding::TooMany, KillStanding::SameVictim])
            ->orWhere(fn (Builder $query) => $query->where('standing', KillStanding::Unconfirmed)->whereNotNull('suspicion')));
    }

    public function isSuspicious(): bool
    {
        return match ($this->standing) {
            KillStanding::TooMany, KillStanding::SameVictim => true,
            KillStanding::Unconfirmed => $this->suspicion !== null,
            KillStanding::Counted, KillStanding::AtControls => false,
        };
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
