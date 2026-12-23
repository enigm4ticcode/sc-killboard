<?php

namespace App\Models;

use Database\Factories\ChannelGuestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Somebody who has their new kills posted in a channel that another player chose, and invited them to
 * (App\Services\Discord\Invitations).
 */
#[Table('discord_channel_guests')]
#[Fillable(['discord_channel_id', 'user_id'])]
class ChannelGuest extends Model
{
    /** @use HasFactory<ChannelGuestFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<DiscordChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(DiscordChannel::class, 'discord_channel_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
