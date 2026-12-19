<?php

namespace App\Models;

use Database\Factories\PlayerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A Star Citizen pilot. Names keep the spelling the game uses; name_key is the lower-case form that
 * makes them unique and that lookups go through. Somebody who asked to be removed stays as a pilot without
 * their name; "removed_key" recognizes the name when it is reported again (App\Services\Kills\Moderation).
 *
 * "avatar" is the address of the pilot's picture on RSI. Pages never show it: they show the site's own copy,
 * "picture_hash", which was made from the address in "picture_source" (App\Services\Pictures\Pictures).
 */
#[Fillable(['name', 'user_id', 'organization_id', 'avatar', 'picture_hash', 'picture_source', 'verified_at', 'profile_checked_at'])]
class Player extends Model
{
    /** @use HasFactory<PlayerFactory> */
    use HasFactory;

    /** Characters RSI allows in a handle. */
    public const NAME_PATTERN = '/^[A-Za-z0-9_-]{1,60}$/';

    /** What a removed pilot is called from then on. Nobody can report under such a name or claim it. */
    public const REMOVED_NAME_PATTERN = '/^Removed_Pilot_\d+$/i';

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'profile_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Player $player): void {
            $player->name_key = self::key($player->name);
        });
    }

    public static function key(string $name): string
    {
        return Str::lower(trim($name));
    }

    /**
     * Recognizes a removed pilot's name without keeping it.
     */
    public static function removedKey(string $name): string
    {
        return hash('sha256', self::key($name));
    }

    public static function findByName(string $name): ?self
    {
        return self::query()->where('name_key', self::key($name))->first();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<PlayerGameId, $this>
     */
    public function gameIds(): HasMany
    {
        return $this->hasMany(PlayerGameId::class);
    }

    /**
     * @return HasMany<Kill, $this>
     */
    public function kills(): HasMany
    {
        return $this->hasMany(Kill::class, 'killer_id');
    }

    /**
     * @return HasMany<Kill, $this>
     */
    public function losses(): HasMany
    {
        return $this->hasMany(Kill::class, 'victim_id');
    }
}
