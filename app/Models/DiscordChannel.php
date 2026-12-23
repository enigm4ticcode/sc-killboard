<?php

namespace App\Models;

use App\Enums\ChannelPurpose;
use App\Services\Discord\Webhook;
use Database\Factories\DiscordChannelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A channel in Discord the site may post to, through a webhook: an address that lets whoever knows it post in that one
 * channel and do nothing else. The secret half of it, "token", is stored encrypted and never leaves the server.
 *
 * A channel with a user gets that player's new kills, and those of everybody the player has invited. One without is the site's own (ChannelPurpose). "is_ours" is a
 * webhook that Discord made for this site when somebody chose the channel, so the site deletes it again; one that a
 * person made by hand is theirs.
 */
#[Fillable(['user_id', 'purpose', 'webhook_id', 'token', 'is_ours', 'guild_id', 'channel_id', 'name', 'invitation', 'locale', 'failure', 'last_entry_id'])]
#[Hidden(['webhook_id', 'token'])]
class DiscordChannel extends Model
{
    /** What "failure" says when it is one of the usual reasons (Channels::fail). */
    public const string GONE = 'gone';

    public const string NEEDS_A_TAG = 'needs_tag';

    public const string IS_NO_FORUM = 'no_forum';

    /** @use HasFactory<DiscordChannelFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'purpose' => ChannelPurpose::class,
            'token' => 'encrypted',
            'is_ours' => 'boolean',
            'last_entry_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whose kills go there besides those of the player who chose it.
     *
     * @return HasMany<ChannelGuest, $this>
     */
    public function guests(): HasMany
    {
        return $this->hasMany(ChannelGuest::class);
    }

    /**
     * The channels that get the kills of a player: their own, and those they were invited to.
     *
     * @param  Builder<DiscordChannel>  $query
     */
    public function scopeForKillsOf(Builder $query, User $user): void
    {
        $query->where(fn (Builder $query) => $query->where('user_id', $user->id)
            ->orWhereIn('id', ChannelGuest::query()->where('user_id', $user->id)->select('discord_channel_id')));
    }

    /**
     * Channels Discord still lets the site post in, as far as the site knows.
     *
     * @param  Builder<DiscordChannel>  $query
     */
    public function scopeWorking(Builder $query): void
    {
        $query->whereNull('failure');
    }

    /**
     * Whether this is a certain channel in Discord. Two players can have chosen the same one, each with a webhook.
     */
    public function isSamePlaceAs(?string $channelId): bool
    {
        return $channelId !== null && $this->channel_id === $channelId;
    }

    public function webhook(): Webhook
    {
        return new Webhook($this->webhook_id, $this->token);
    }

    /**
     * Where the channel, or a thread in it, opens in Discord.
     */
    public function url(?string $threadId = null): ?string
    {
        $channel = $threadId ?? $this->channel_id;

        return $this->guild_id === null || $channel === null ? null : "https://discord.com/channels/{$this->guild_id}/{$channel}";
    }
}
