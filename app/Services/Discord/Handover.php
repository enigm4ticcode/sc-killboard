<?php

namespace App\Services\Discord;

use App\Enums\AuditAction;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Passes a channel on from the player who runs it to one of those they invited, so that it goes on for everybody when
 * they no longer want it. That player has to agree: others see their name from then on, and it is theirs to look after.
 */
class Handover
{
    public function __construct(private readonly AuditLog $log) {}

    /**
     * Offers it to one of the guests. An offer to somebody else ends with that.
     */
    public function offer(User $owner, int $channelId, int $guestId): bool
    {
        return DB::transaction(function () use ($owner, $channelId, $guestId): bool {
            $channel = $owner->discordChannels()->whereKey($channelId)->lockForUpdate()->first();
            $guest = $channel?->guests()->whereKey($guestId)->first();

            if ($guest === null) {
                return false;
            }

            $channel->guests()->whereKeyNot($guest->id)->update(['offered_at' => null]);

            return $guest->update(['offered_at' => now()]);
        });
    }

    /**
     * The two change places. Whoever ran it stays as a guest, and everybody else, the name and the link as they are.
     */
    public function accept(User $user, int $channelId): bool
    {
        return DB::transaction(function () use ($user, $channelId): bool {
            // The offer may be taken back, or the channel ended, at this moment.
            $channel = DiscordChannel::query()->whereKey($channelId)->lockForUpdate()->first();
            $guest = $channel?->guests()->where('user_id', $user->id)->whereNotNull('offered_at')->first();

            if ($guest === null) {
                return false;
            }

            $before = $channel->user_id;
            $guest->delete();
            $channel->update(['user_id' => $user->id]);
            ChannelGuest::query()->create(['discord_channel_id' => $channel->id, 'user_id' => $before]);
            $this->log->record(AuditAction::ChannelTakenOver, $user->id, ['account' => $before]);

            return true;
            // Once more if the database ends it because the other account is being deleted at this moment.
        }, attempts: 3);
    }
}
