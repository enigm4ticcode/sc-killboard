<?php

namespace App\Services\Discord;

use App\Enums\AuditAction;
use App\Enums\ChannelPurpose;
use App\Jobs\DeleteWebhook;
use App\Models\AuditEntry;
use App\Models\DiscordChannel;
use App\Models\EndedChannel;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * The channels in Discord the site posts to: added when somebody chose one, and taken back.
 */
class Channels
{
    /**
     * How many channels a player can have their kills posted in, their own and those of others together. A pilot can be
     * in ten organizations at RSI.
     */
    public const int MOST = 10;

    public function __construct(private readonly AuditLog $log) {}

    /**
     * The site's own channel for something.
     */
    public function ofSite(ChannelPurpose $purpose): ?DiscordChannel
    {
        return DiscordChannel::query()->whereNull('user_id')->where('purpose', $purpose)->first();
    }

    /**
     * Remembers a channel. A player can have several, the site has one for each purpose: a new one takes its place.
     *
     * @param  array<string, mixed>  $facts  the webhook as Discord describes it
     * @param  bool  $isOurs  whether Discord made the webhook for this site
     */
    public function add(?User $user, ChannelPurpose $purpose, Webhook $webhook, array $facts, bool $isOurs): DiscordChannel
    {
        return DB::transaction(function () use ($user, $purpose, $webhook, $facts, $isOurs): DiscordChannel {
            $previous = $user === null ? $this->ofSite($purpose) : null;

            if ($previous !== null) {
                $this->forget($previous, $previous->webhook_id !== $webhook->id);
            }

            $channel = DiscordChannel::query()->create([
                'user_id' => $user?->id,
                'purpose' => $purpose,
                'webhook_id' => $webhook->id,
                'token' => $webhook->token,
                'is_ours' => $isOurs,
                'guild_id' => self::number($facts['guild_id'] ?? null),
                'channel_id' => self::number($facts['channel_id'] ?? null),
                'locale' => app()->getLocale(),
                // The log starts with what happens from now on.
                'last_entry_id' => $purpose === ChannelPurpose::Log ? (int) AuditEntry::query()->max('id') : null,
            ]);

            $this->log->record(AuditAction::ChannelAdded, $user?->id, ['purpose' => $purpose->value]);

            return $channel;
        });
    }

    /**
     * Puts a channel in order that had stopped working and was chosen again. Its name and whoever was invited stay.
     *
     * @param  array<string, mixed>  $facts  the new webhook as Discord describes it
     */
    public function mend(DiscordChannel $channel, Webhook $webhook, array $facts): void
    {
        DB::transaction(function () use ($channel, $webhook, $facts): void {
            if ($channel->is_ours) {
                DeleteWebhook::dispatch($channel->webhook_id, $channel->token)->afterCommit();
            }

            $channel->update([
                'webhook_id' => $webhook->id,
                'token' => $webhook->token,
                'is_ours' => true,
                'guild_id' => self::number($facts['guild_id'] ?? null),
                'locale' => app()->getLocale(),
                'failure' => null,
            ]);
            $this->log->record(AuditAction::ChannelAdded, $channel->user_id, ['purpose' => $channel->purpose->value]);
        });
    }

    /**
     * Stops posting in a channel, for everybody whose kills went there. What was posted there stays.
     */
    public function remove(DiscordChannel $channel): void
    {
        DB::transaction(function () use ($channel): void {
            // Somebody may be taking it over at this moment: then it is no longer this player's to stop.
            if (DiscordChannel::query()->whereKey($channel->id)->where('user_id', $channel->user_id)->lockForUpdate()->doesntExist()) {
                return;
            }

            $this->forget($channel, true);
            $this->log->record(AuditAction::ChannelRemoved, $channel->user_id, ['purpose' => $channel->purpose->value]);
        });
    }

    /**
     * For an account that is deleted.
     */
    public function removeAllOf(User $user): void
    {
        $user->discordChannels()->lockForUpdate()->get()->each(fn (DiscordChannel $channel) => $this->forget($channel, true));
        // Last: when somebody has just taken a channel over, this account has become a guest there.
        $user->channelVisits()->delete();
        $user->endedChannels()->delete();
    }

    /**
     * Notes that Discord no longer lets the site post in a channel. It is not asked again until somebody has chosen
     * the channel anew, or tried it out. The usual reasons have a word, which the admin pages explain; for the others
     * it is what Discord said.
     */
    public function fail(DiscordChannel $channel, DiscordRefused|WebhookGone $why): void
    {
        $channel->update(['failure' => match (true) {
            $why instanceof WebhookGone => DiscordChannel::GONE,
            $why->reason === DiscordRefused::NEEDS_A_TAG => DiscordChannel::NEEDS_A_TAG,
            $why->reason === DiscordRefused::IS_NO_FORUM => DiscordChannel::IS_NO_FORUM,
            default => mb_substr($why->getMessage(), 0, 255),
        }]);
    }

    /**
     * @param  bool  $alsoInDiscord  whether the webhook goes too, if it is one Discord made for this site
     */
    private function forget(DiscordChannel $channel, bool $alsoInDiscord): void
    {
        // Their account page tells everybody who had joined.
        EndedChannel::query()->insert($channel->guests()->pluck('user_id')->map(fn (int $guest): array => [
            'user_id' => $guest, 'name' => $channel->name ?? '', 'owner_id' => $channel->user_id, 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        $channel->delete();

        if ($alsoInDiscord && $channel->is_ours) {
            DeleteWebhook::dispatch($channel->webhook_id, $channel->token)->afterCommit();
        }
    }

    /**
     * Discord's numbers are too large for a number in JSON, so they come as text. They end up in addresses.
     */
    private static function number(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{1,25}$/D', $value) === 1 ? $value : null;
    }
}
