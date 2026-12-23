<?php

namespace App\Services\Discord;

use App\Enums\ChannelPurpose;
use App\Models\AuditEntry;
use App\Models\DiscordChannel;
use App\Models\Feedback;
use Illuminate\Database\Eloquent\Builder;

/**
 * Brings what waits in the database to the owner's channels in Discord: feedback, each in a thread of its own, and the
 * log. It runs every minute (routes/console.php) and starts where it stopped, so nothing is lost while Discord is away
 * or no channel is set up, and a day with many new accounts makes few messages.
 */
class OwnerRelay
{
    /** Messages in one run. Discord lets a webhook post 30 a minute in a channel. */
    private const int MESSAGES = 10;

    /** An entry can get its number a moment before it is stored for others to see. */
    private const int SETTLE_SECONDS = 10;

    public function __construct(private readonly DiscordApi $discord, private readonly Channels $channels) {}

    public function hasWork(): bool
    {
        $feedback = $this->channel(ChannelPurpose::Feedback);
        $log = $this->channel(ChannelPurpose::Log);

        return ($feedback !== null && $this->waiting()->exists()) || ($log !== null && $this->unposted($log)->exists());
    }

    public function run(): void
    {
        try {
            $this->postFeedback();
            $this->postLog();
        } catch (DiscordUnavailable) {
            // The next run goes on from here.
            return;
        }
    }

    /**
     * @throws DiscordUnavailable
     */
    private function postFeedback(): void
    {
        $channel = $this->channel(ChannelPurpose::Feedback);

        if ($channel === null) {
            return;
        }

        foreach ($this->waiting()->with('user.players')->oldest('id')->limit(self::MESSAGES)->get() as $feedback) {
            $posted = $this->postOne($channel, $feedback);

            if ($posted === null) {
                return;
            }

            $feedback->update(['posted_at' => now(), 'thread_id' => is_string($posted['channel_id'] ?? null) ? $posted['channel_id'] : null]);
        }
    }

    /**
     * Discord takes no message with an address it thinks is harmful, for one. Then the thread is opened without the
     * text, which is on the admin page: a feedback that never gets there would hold up all that follow.
     *
     * @return array<string, mixed>|null
     *
     * @throws DiscordUnavailable
     */
    private function postOne(DiscordChannel $channel, Feedback $feedback): ?array
    {
        try {
            return $this->discord->post($channel->webhook(), FeedbackMessage::of($feedback, $channel->locale));
        } catch (DiscordRefused $exception) {
            if ($exception->isAboutTheChannel()) {
                $this->channels->fail($channel, $exception);

                return null;
            }

            report($exception);

            return $this->post($channel, FeedbackMessage::withoutText($feedback, $channel->locale));
        } catch (WebhookGone $exception) {
            $this->channels->fail($channel, $exception);

            return null;
        }
    }

    /**
     * @throws DiscordUnavailable
     */
    private function postLog(): void
    {
        $channel = $this->channel(ChannelPurpose::Log);

        for ($messages = 0; $channel !== null && $messages < self::MESSAGES; $messages++) {
            $entries = $this->unposted($channel)->oldest('id')->limit(LogMessage::MOST)->get();

            if ($entries->isEmpty() || $this->post($channel, LogMessage::of($entries, $channel->locale)) === null) {
                return;
            }

            $channel->update(['last_entry_id' => $entries->last()->id]);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null null when this channel takes no messages any more, which the admin page says
     *
     * @throws DiscordUnavailable
     */
    private function post(DiscordChannel $channel, array $message): ?array
    {
        try {
            return $this->discord->post($channel->webhook(), $message);
        } catch (WebhookGone|DiscordRefused $exception) {
            report_if($exception instanceof DiscordRefused, $exception);
            $this->channels->fail($channel, $exception);
        }

        return null;
    }

    private function channel(ChannelPurpose $purpose): ?DiscordChannel
    {
        $channel = $this->channels->ofSite($purpose);

        return $channel?->failure === null ? $channel : null;
    }

    /**
     * @return Builder<Feedback>
     */
    private function waiting(): Builder
    {
        return Feedback::query()->whereNull('posted_at');
    }

    /**
     * @return Builder<AuditEntry>
     */
    private function unposted(DiscordChannel $channel): Builder
    {
        return AuditEntry::query()->where('id', '>', $channel->last_entry_id ?? 0)->where('created_at', '<=', now()->subSeconds(self::SETTLE_SECONDS));
    }
}
