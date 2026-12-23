<?php

namespace App\Services\Discord;

use App\Enums\AuditAction;
use App\Models\ChannelGuest;
use App\Models\DiscordChannel;
use App\Models\User;
use App\Services\Audit\AuditLog;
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
        $channels = DiscordChannel::query()->forKillsOf($user)->get();

        return match (true) {
            $channels->contains(fn (DiscordChannel $other): bool => $other->is($channel) || $other->isSamePlaceAs($channel->channel_id)) => ChoiceOutcome::Already,
            $channels->count() >= Channels::MOST => ChoiceOutcome::TooMany,
            $channel->guests()->count() >= self::GUESTS => ChoiceOutcome::Full,
            default => null,
        };
    }

    public function join(User $user, DiscordChannel $channel): ChoiceOutcome
    {
        $obstacle = $this->obstacle($user, $channel);

        if ($obstacle !== null) {
            return $obstacle;
        }

        DB::transaction(function () use ($user, $channel): void {
            // Pressed twice, the second one finds the first.
            if (ChannelGuest::query()->createOrFirst(['discord_channel_id' => $channel->id, 'user_id' => $user->id])->wasRecentlyCreated) {
                $this->log->record(AuditAction::ChannelJoined, $user->id, ['account' => $channel->user_id]);
            }
        });

        return ChoiceOutcome::Joined;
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
