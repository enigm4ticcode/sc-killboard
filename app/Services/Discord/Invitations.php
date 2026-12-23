<?php

namespace App\Services\Discord;

use App\Enums\AuditAction;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lets players have their kills posted in a channel that somebody else chose. Discord lets only those choose a channel
 * who may manage webhooks in that server, which most members of an organization may not. So one who may chooses it,
 * and sends the others a link; each of them agrees for themselves.
 *
 * Whoever has the link can join. A new link ends the old one, and those who are in stay.
 */
class Invitations
{
    /** How many can join a channel. Discord takes only so many messages a minute for one. */
    public const int GUESTS = 500;

    private const int CODE = 24;

    public function __construct(private readonly AuditLog $log) {}

    /**
     * The channel a link leads to, while it can be joined.
     */
    public function find(string $code): ?DiscordChannel
    {
        $channel = preg_match('/^[A-Za-z0-9]{'.self::CODE.'}$/D', $code) === 1
            ? DiscordChannel::query()->working()->with('user')->where('invitation', $code)->first()
            : null;

        return $channel?->user === null || $channel->user->isBanned() ? null : $channel;
    }

    public function renew(DiscordChannel $channel): void
    {
        $channel->update(['invitation' => Str::random(self::CODE)]);
    }

    /**
     * Why somebody cannot join, or need not.
     */
    public function obstacle(User $user, DiscordChannel $channel): ?ChoiceOutcome
    {
        $channels = DiscordChannel::query()->forKillsOf($user)->get()
            // Joining ends these (endStopped).
            ->reject(fn (DiscordChannel $other): bool => $other->user_id !== $user->id && $other->failure !== null && $other->isSamePlaceAs($channel->channel_id));

        return match (true) {
            $channels->contains(fn (DiscordChannel $other): bool => $other->is($channel) || ($other->failure === null && $other->isSamePlaceAs($channel->channel_id))) => ChoiceOutcome::Already,
            $channels->count() >= Channels::MOST => ChoiceOutcome::TooMany,
            $channel->guests()->count() >= self::GUESTS => ChoiceOutcome::Full,
            default => null,
        };
    }

    public function join(User $user, DiscordChannel $channel): ChoiceOutcome
    {
        return DB::transaction(function () use ($user, $channel): ChoiceOutcome {
            // One after the other: the player who chose it may be stopping it or making a new link at this moment, and
            // two people may be taking the last place.
            $isStillOpen = DiscordChannel::query()->working()->whereKey($channel->id)->where('invitation', $channel->invitation)->lockForUpdate()->exists();
            $obstacle = $isStillOpen ? $this->obstacle($user, $channel) : ChoiceOutcome::Failed;

            if ($obstacle !== null) {
                return $obstacle;
            }

            $this->endStopped($user, $channel->channel_id);

            // Pressed twice, the second one finds the first.
            if (ChannelGuest::query()->createOrFirst(['discord_channel_id' => $channel->id, 'user_id' => $user->id])->wasRecentlyCreated) {
                $this->log->record(AuditAction::ChannelJoined, $user->id, ['account' => $channel->user_id]);
            }

            return ChoiceOutcome::Joined;
        });
    }

    /**
     * For somebody whose kills go to a channel in Discord again, in another way: where they had been invited to it
     * before and it stopped working, they are no longer needed.
     */
    public function endStopped(User $user, ?string $channelId): void
    {
        if ($channelId === null) {
            return;
        }

        $user->channelVisits()
            ->with('channel')
            ->whereHas('channel', fn (Builder $channels) => $channels->whereNotNull('failure')->where('channel_id', $channelId))
            ->get()
            ->each($this->end(...));
    }

    /**
     * Somebody no longer wants their kills there, or the player who chose the channel does not. What was posted stays.
     */
    public function end(ChannelGuest $guest): void
    {
        DB::transaction(function () use ($guest): void {
            $guest->delete();
            $this->log->record(AuditAction::ChannelLeft, $guest->user_id, ['account' => $guest->channel->user_id]);
        });
    }
}
