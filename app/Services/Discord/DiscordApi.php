<?php

namespace App\Services\Discord;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Everything the site asks of Discord besides signing people in: posting in a channel through its webhook, looking at
 * a webhook, deleting one, and learning which channel a person has chosen.
 *
 * Discord shuts out an address on the internet that keeps making requests it refuses, so a break is kept for all of
 * them together: while Discord is away, or asks everybody here to slow down, nobody asks at all.
 */
class DiscordApi
{
    private const string PAUSED_UNTIL = 'discord.paused-until';

    private const int PAUSE_SECONDS = 60;

    private const int LONGEST_PAUSE_SECONDS = 3600;

    /**
     * @param  array<string, mixed>  $message  the body, as Discord describes it for "Execute Webhook"
     * @return array<string, mixed> the message as it was posted. The first one of a new thread names the thread as its channel
     *
     * @throws DiscordRefused|DiscordUnavailable|WebhookGone
     */
    public function post(Webhook $webhook, array $message): array
    {
        return $this->ask(fn (PendingRequest $request): Response => $request
            // The answer comes when the message is really there, and says when it is not.
            ->withQueryParameters(['wait' => 'true'])
            // Nobody gets a ping, whatever a name or a text says.
            ->post($webhook->address(), [...$message, 'allowed_mentions' => ['parse' => []]]));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws DiscordRefused|DiscordUnavailable|WebhookGone
     */
    public function look(Webhook $webhook): array
    {
        return $this->ask(fn (PendingRequest $request): Response => $request->get($webhook->address()));
    }

    /**
     * One that is gone already is what was wanted.
     *
     * @throws DiscordRefused|DiscordUnavailable
     */
    public function delete(Webhook $webhook): void
    {
        try {
            $this->ask(fn (PendingRequest $request): Response => $request->delete($webhook->address()));
        } catch (WebhookGone) {
            return;
        }
    }

    /**
     * The webhook Discord made for the channel a person has just chosen (ChannelPicker).
     *
     * @return array<string, mixed>
     *
     * @throws DiscordRefused|DiscordUnavailable|WebhookGone
     */
    public function chosenWebhook(#[\SensitiveParameter] string $code, string $redirect): array
    {
        $answer = $this->ask(fn (PendingRequest $request): Response => $request->asForm()
            ->withBasicAuth((string) config('services.discord.client_id'), (string) config('services.discord.client_secret'))
            ->post('https://discord.com/api/v10/oauth2/token', [
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect,
            ]));

        return is_array($answer['webhook'] ?? null) ? $answer['webhook'] : throw new DiscordRefused('Discord named no webhook.');
    }

    /**
     * How many seconds nothing is asked of Discord from now on, or 0.
     */
    public function pausedFor(): int
    {
        return max(0, (int) Cache::get(self::PAUSED_UNTIL, 0) - now()->getTimestamp());
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @return array<string, mixed>
     *
     * @throws DiscordRefused|DiscordUnavailable|WebhookGone
     */
    private function ask(callable $send): array
    {
        $pause = $this->pausedFor();

        if ($pause > 0) {
            throw new DiscordUnavailable('Discord is being left alone for a while.', $pause);
        }

        try {
            $response = $send($this->request());
        } catch (ConnectionException $exception) {
            $this->pause(self::PAUSE_SECONDS);

            // Without the previous one: its text holds the address, and with that the secret.
            throw new DiscordUnavailable('Discord does not answer: '.class_basename($exception), self::PAUSE_SECONDS);
        }

        if ($response->successful()) {
            return (array) $response->json();
        }

        $reason = is_int($response->json('code')) ? $response->json('code') : null;

        throw match (true) {
            $response->tooManyRequests() => $this->tooMany($response),
            $response->serverError() => $this->away($response),
            $response->notFound(), $response->unauthorized() => new WebhookGone("Discord answered {$response->status()} (code {$reason})."),
            default => new DiscordRefused("Discord answered {$response->status()} (code {$reason}): ".mb_substr((string) $response->json('message'), 0, 200), $reason),
        };
    }

    /**
     * Discord counts per channel, and then only this channel waits. An answer that is "global", or comes from the
     * servers in front of Discord and so is no JSON, is meant for everything this site asks.
     */
    private function tooMany(Response $response): DiscordUnavailable
    {
        $seconds = (int) ceil((float) ($response->json('retry_after') ?? $response->header('Retry-After') ?: self::PAUSE_SECONDS));
        $seconds = min(self::LONGEST_PAUSE_SECONDS, max(1, $seconds));

        if ($response->json('global') === true || $response->json('retry_after') === null) {
            $this->pause($seconds);
        }

        return new DiscordUnavailable('Discord asks for fewer requests.', $seconds);
    }

    private function away(Response $response): DiscordUnavailable
    {
        $this->pause(self::PAUSE_SECONDS);

        return new DiscordUnavailable("Discord has trouble: {$response->status()}.", self::PAUSE_SECONDS);
    }

    private function pause(int $seconds): void
    {
        Cache::put(self::PAUSED_UNTIL, now()->getTimestamp() + $seconds, $seconds);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            // Discord asks for this form of a name, with an address.
            ->withUserAgent('DiscordBot ('.config('app.url').', 1.0)')
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout(8);
    }
}
