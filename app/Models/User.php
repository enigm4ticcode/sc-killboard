<?php

namespace App\Models;

use App\Enums\AdminRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A person who signed in with Discord. Their in-game pilots are players.
 *
 * "admin_role" opens the admin pages. It is not fillable: only the command accounts:admin makes an admin, and only an
 * admin makes a sub-admin (Admin\RoleController).
 *
 * "terms_version" is the newest terms of use the account agreed to (App\Services\Terms).
 *
 * A ban begins at "banned_at" and ends at "banned_until", or never when that is null. What it holds, and what is left of
 * it afterwards, is in the table "bans" (App\Services\Kills\Bans).
 */
#[Fillable(['discord_id', 'name', 'avatar', 'rsi_code'])]
#[Hidden(['discord_id', 'rsi_code', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    protected function casts(): array
    {
        return ['banned_at' => 'datetime', 'banned_until' => 'datetime', 'closed_at' => 'datetime', 'admin_role' => AdminRole::class];
    }

    public function isBanned(): bool
    {
        return $this->banned_at !== null && ($this->banned_until === null || $this->banned_until->isFuture());
    }

    /**
     * Nobody here has a password. Laravel remembers no browser of somebody whose password is null.
     */
    public function getAuthPassword(): string
    {
        return '';
    }

    /**
     * Reads the account again and keeps it from changing until the transaction is over, for what depends on whether it
     * is banned.
     */
    public function lockAndRefresh(): static
    {
        static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

        return $this->refresh();
    }

    /**
     * What limits go by: the same after somebody has deleted the account and signed in again, and it does not show
     * which account at Discord it stands for.
     */
    public function limitKey(): string
    {
        return hash_hmac('sha256', (string) $this->discord_id, (string) config('app.key'));
    }

    /**
     * @param  Builder<User>  $users
     */
    #[Scope]
    protected function banned(Builder $users): void
    {
        $users->whereNotNull('banned_at')->where(fn (Builder $users) => $users->whereNull('banned_until')->orWhere('banned_until', '>', now()));
    }

    /**
     * @return HasMany<Player, $this>
     */
    public function players(): HasMany
    {
        return $this->hasMany(Player::class);
    }

    /**
     * How long their kills and losses are held back, when an admin has protected them. It can be over.
     *
     * @return HasOne<Protection, $this>
     */
    public function protection(): HasOne
    {
        return $this->hasOne(Protection::class);
    }

    /**
     * @return HasMany<KillReport, $this>
     */
    public function killReports(): HasMany
    {
        return $this->hasMany(KillReport::class);
    }

    /**
     * @return HasMany<TermsAgreement, $this>
     */
    public function termsAgreements(): HasMany
    {
        return $this->hasMany(TermsAgreement::class);
    }

    /**
     * The channels in Discord this person has chosen for their new kills.
     *
     * @return HasMany<DiscordChannel, $this>
     */
    public function discordChannels(): HasMany
    {
        return $this->hasMany(DiscordChannel::class);
    }

    /**
     * Where they are a guest: channels of others, who invited them.
     *
     * @return HasMany<ChannelGuest, $this>
     */
    public function channelVisits(): HasMany
    {
        return $this->hasMany(ChannelGuest::class);
    }

    /**
     * What tells them that a channel they had joined has ended.
     *
     * @return HasMany<EndedChannel, $this>
     */
    public function endedChannels(): HasMany
    {
        return $this->hasMany(EndedChannel::class);
    }

    /**
     * @return HasMany<Feedback, $this>
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }
}
