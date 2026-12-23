<?php

namespace App\Services\Discord;

use App\Jobs\PostKills;
use App\Models\DiscordChannel;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;

/**
 * Sends a player's new kills to the channels in Discord they have chosen on their account page.
 */
class KillAnnouncer
{
    /** An app that was offline brings the kills of days. They go on the board, but are no news for a channel. */
    private const int NEWS_MINUTES = 60;

    /**
     * Whether a kill that this pilot's own app has just told the site about is worth a message. A kill that only
     * others credit to the pilot never comes here: nobody can fill somebody else's channel with kills they made up.
     */
    public static function isNews(Kill $kill, Player $pilot): bool
    {
        return $kill->killer_id === $pilot->id && $kill->destroyed_at->isAfter(now()->subMinutes(self::NEWS_MINUTES));
    }

    /**
     * @param  list<int>  $killIds
     */
    public function announce(User $user, array $killIds): void
    {
        if ($killIds === []) {
            return;
        }

        $user->discordChannels()->working()->get()->each(function (DiscordChannel $channel) use ($killIds): void {
            foreach (array_chunk($killIds, KillMessage::MOST) as $some) {
                PostKills::dispatch($channel->id, $some);
            }
        });
    }
}
