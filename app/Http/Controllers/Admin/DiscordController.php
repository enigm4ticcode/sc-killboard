<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ChannelPurpose;
use App\Jobs\RelayToOwner;
use App\Models\DiscordChannel;
use App\Services\Discord\ChannelPicker;
use App\Services\Discord\Channels;
use App\Services\Discord\DiscordApi;
use App\Services\Discord\DiscordRefused;
use App\Services\Discord\DiscordUnavailable;
use App\Services\Discord\SiteMessage;
use App\Services\Discord\Webhook;
use App\Services\Discord\WebhookGone;
use App\Support\AdminText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The site's own channels in Discord: a forum, where each feedback gets a thread of its own, and a channel for the log.
 *
 * The channel for the log is chosen on Discord's own page, like the channels of the players. That page does not offer
 * forums, so for the forum an admin makes a webhook by hand and pastes its address.
 *
 * @see https://github.com/discord/discord-api-docs/issues/7056
 */
class DiscordController extends AdminController
{
    public function __construct(private readonly DiscordApi $discord, private readonly Channels $channels) {}

    public function show(): Response
    {
        return $this->page('Discord', [
            'canChoose' => ChannelPicker::isSetUp(),
            'feedback' => self::present($this->channels->ofSite(ChannelPurpose::Feedback)),
            'log' => self::present($this->channels->ofSite(ChannelPurpose::Log)),
        ]);
    }

    /**
     * To Discord's page. ChosenChannelController goes on when the admin comes back.
     */
    public function chooseLog(Request $request, ChannelPicker $picker): SymfonyResponse
    {
        abort_unless(ChannelPicker::isSetUp(), 404);

        // A page gets here too, after somebody agreed to the terms of use, and cannot follow to another site by itself.
        return Inertia::location($picker->address($request, ChannelPurpose::Log));
    }

    public function saveFeedback(Request $request): RedirectResponse
    {
        $address = $request->input('address');
        $webhook = is_string($address) ? Webhook::fromAddress($address) : null;

        if ($webhook === null) {
            return self::refuse(AdminText::say('discord.no_address'));
        }

        if (DiscordChannel::query()->where('webhook_id', $webhook->id)->where('purpose', '!=', ChannelPurpose::Feedback)->exists()) {
            return self::refuse(AdminText::say('discord.in_use'));
        }

        try {
            $facts = $this->discord->look($webhook);
            $this->discord->post($webhook, [
                'thread_name' => AdminText::say('post.first_thread'),
                ...SiteMessage::note(AdminText::say('post.first_feedback')),
            ]);
        } catch (WebhookGone|DiscordRefused|DiscordUnavailable $exception) {
            return self::refuse(self::explain($exception));
        }

        $this->channels->add(null, ChannelPurpose::Feedback, $webhook, $facts, isOurs: false);
        RelayToOwner::dispatch();

        return to_route('admin.discord')->with('notice', AdminText::say('discord.feedback_saved'));
    }

    /**
     * Posts a message, so that an admin sees that a channel works. One that had stopped working is used again after it.
     */
    public function test(ChannelPurpose $purpose): RedirectResponse
    {
        $channel = $this->channels->ofSite($purpose);
        abort_if($channel === null, 404);

        try {
            $this->discord->post($channel->webhook(), [
                ...($purpose === ChannelPurpose::Feedback ? ['thread_name' => AdminText::say('post.test_thread')] : []),
                ...SiteMessage::note(AdminText::say('post.test')),
            ]);
        } catch (WebhookGone|DiscordRefused|DiscordUnavailable $exception) {
            if ($exception instanceof DiscordUnavailable) {
                return $this->tested($purpose, 'problem', self::explain($exception));
            }

            // The page says why beside it, as long as it is so.
            $this->channels->fail($channel, $exception);

            return $this->tested($purpose, 'problem', AdminText::say('discord.test_failed'));
        }

        $channel->update(['failure' => null]);

        return $this->tested($purpose, 'notice', AdminText::say('discord.tested'));
    }

    /**
     * The answer belongs to the button, which can be far down on the page.
     */
    private function tested(ChannelPurpose $purpose, string $kind, string $text): RedirectResponse
    {
        return to_route('admin.discord')->with($kind, $text)->with('about', $purpose->value);
    }

    public function destroy(ChannelPurpose $purpose): RedirectResponse
    {
        $channel = $this->channels->ofSite($purpose);

        if ($channel !== null) {
            $this->channels->remove($channel);
        }

        return to_route('admin.discord')->with('notice', AdminText::say('discord.removed'));
    }

    /**
     * Never the address: whoever has it can post in the channel.
     *
     * @return array{url: string|null, since: string, failure: string|null, canStay: bool}|null
     */
    private static function present(?DiscordChannel $channel): ?array
    {
        return $channel === null ? null : [
            'url' => $channel->url(),
            'since' => $channel->created_at->toJSON(),
            'failure' => match ($channel->failure) {
                null => null,
                DiscordChannel::GONE => AdminText::say('discord.webhook_gone'),
                DiscordChannel::IS_NO_FORUM => AdminText::say('discord.no_forum'),
                DiscordChannel::NEEDS_A_TAG => AdminText::say('discord.needs_tag').' '.AdminText::say('discord.then_test'),
                default => AdminText::say('discord.refused', ['why' => $channel->failure]),
            },
            // Whether it can be put right in Discord, without another webhook.
            'canStay' => $channel->failure === DiscordChannel::NEEDS_A_TAG,
        ];
    }

    private static function explain(WebhookGone|DiscordRefused|DiscordUnavailable $exception): string
    {
        return match (true) {
            $exception instanceof WebhookGone => AdminText::say('discord.unknown_webhook'),
            $exception instanceof DiscordUnavailable => AdminText::say('discord.unavailable'),
            $exception->reason === DiscordRefused::IS_NO_FORUM => AdminText::say('discord.no_forum'),
            $exception->reason === DiscordRefused::NEEDS_A_TAG => AdminText::say('discord.needs_tag'),
            default => AdminText::say('discord.refused', ['why' => $exception->getMessage()]),
        };
    }

    /**
     * Back to the form, and not as a ValidationException: with that, the session would keep the address for the next page.
     */
    private static function refuse(string $why): RedirectResponse
    {
        return back()->withErrors(['address' => $why]);
    }
}
