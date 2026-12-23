<?php

namespace App\Services\Discord;

use App\Enums\ChannelPurpose;
use App\Jobs\DeleteWebhook;
use App\Models\DiscordChannel;
use App\Models\User;
use App\Support\AdminText;
use App\Support\StructuredData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * What happens after somebody has chosen a channel on Discord's page (ChannelPicker): the site fetches the webhook,
 * posts a first message, so that the person sees that it is the right channel and that it works, and remembers it.
 */
class ChosenChannel
{
    public function __construct(private readonly DiscordApi $discord, private readonly Channels $channels, private readonly Invitations $invitations) {}

    /**
     * @param  User|null  $user  whose kills go there, or null for a channel of the site's own
     */
    public function connect(Request $request, ?User $user, ChannelPurpose $purpose): ChoiceOutcome
    {
        if ($request->query('error') === 'access_denied') {
            return ChoiceOutcome::Cancelled;
        }

        $code = $request->query('code');

        if (! is_string($code)) {
            return ChoiceOutcome::Failed;
        }

        try {
            $facts = $this->discord->chosenWebhook($code, (string) config('services.discord.redirect'));
        } catch (DiscordRefused|DiscordUnavailable|WebhookGone $exception) {
            Log::warning('Discord did not hand over a chosen channel', ['exception' => $exception->getMessage()]);

            return ChoiceOutcome::Failed;
        }

        $webhook = self::webhook($facts);

        if ($webhook === null) {
            return ChoiceOutcome::Failed;
        }

        // One that stopped working and is chosen again.
        $broken = $user?->discordChannels()->whereNotNull('failure')->where('channel_id', $facts['channel_id'] ?? null)->first();
        $outcome = $user === null || $broken !== null ? null : $this->hasNoUse($user, $facts);

        if ($outcome === null && ! $this->takesMessages($webhook, $user)) {
            $outcome = ChoiceOutcome::Failed;
        }

        if ($outcome !== null) {
            DeleteWebhook::dispatch($webhook->id, $webhook->token);

            return $outcome;
        }

        if ($broken !== null) {
            $this->channels->mend($broken, $webhook, $facts);
        }

        $channel = $broken ?? $this->channels->add($user, $purpose, $webhook, $facts, isOurs: true);

        if ($user !== null) {
            $this->invitations->endStopped($user, $channel->channel_id);
        }

        return $broken === null ? ChoiceOutcome::Added : ChoiceOutcome::Mended;
    }

    /**
     * Why a player needs no further channel, or can have none.
     *
     * @param  array<string, mixed>  $facts
     */
    private function hasNoUse(User $user, array $facts): ?ChoiceOutcome
    {
        $channels = DiscordChannel::query()->forKillsOf($user)->get();

        return match (true) {
            $channels->contains(fn (DiscordChannel $channel): bool => $channel->failure === null && $channel->isSamePlaceAs($facts['channel_id'] ?? null)) => ChoiceOutcome::Already,
            $channels->count() >= Channels::MOST => ChoiceOutcome::TooMany,
            default => null,
        };
    }

    private function takesMessages(Webhook $webhook, ?User $user): bool
    {
        $text = $user === null
            ? AdminText::say('post.first_log')
            : strtr(StructuredData::text('discord.greeting'), [
                '{name}' => DiscordText::plain($user->name),
                '{site}' => DiscordText::link('SC Killboard', '/'),
            ]);

        try {
            $this->discord->post($webhook, SiteMessage::note($text));
        } catch (DiscordUnavailable) {
            // It answered a moment ago, so it is there. The kills are tried again for hours.
            return true;
        } catch (DiscordRefused|WebhookGone $exception) {
            Log::warning('A chosen channel takes no messages', ['exception' => $exception->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private static function webhook(array $facts): ?Webhook
    {
        ['id' => $id, 'token' => $token] = [...['id' => null, 'token' => null], ...$facts];

        return is_string($id) && is_string($token) ? Webhook::fromAddress("https://discord.com/api/webhooks/{$id}/{$token}") : null;
    }
}
