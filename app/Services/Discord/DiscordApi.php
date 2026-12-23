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
 * them together: while Discord is away, or asks everybody here to slow down, nobody asks at all. A webhook that has had
 * as many messages as it may for now waits by itself, and those that come for it in the meantime stand in a line.
 */
class DiscordApi
{
    private const string PAUSED_UNTIL = 'discord.paused-until';

    private const int PAUSE_SECONDS = 60;

    private const int LONGEST_PAUSE_SECONDS = 3600;

    /** Between two messages that wait for the same webhook: Discord takes 30 a minute in a channel. */
    private const int TURN_SECONDS = 2;

    /**
     * @param  array<string, mixed>  $message  the body, as Discord describes it for "Execute Webhook"
     * @return array<string, mixed> the message as it was posted. The first one of a new thread names the thread as its channel
     *
     * @throws DiscordRefused|DiscordUnavailable|WebhookGone
     */
    public function post(Webhook $webhook, array $message): array
    {
        if (Cache::has(self::busyKey($webhook))) {
            throw $this->nextTurn($webhook);
        }

        return $this->ask(fn (PendingRequest $request): Response => $request
            // The answer comes when the message is really there, and says when it is not.
            ->withQueryParameters(['wait' => 'true'])
            // Nobody gets a ping, whatever a name or a text says.
            ->post($webhook->address(), [...$message, 'allowed_mentions' => ['parse' => []]]), $webhook);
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
     * @param  Webhook|null  $postsWith  for a message, which Discord counts for each webhook
     * @return array<string, mixed>
     *
     * @throws DiscordRefused|DiscordUnavailable|WebhookGone
     */
    private function ask(callable $send, ?Webhook $postsWith = null): array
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
            if ($postsWith !== null && $response->header('X-RateLimit-Remaining') === '0') {
                // That was the last one for now: the next would be refused.
                $this->rest($postsWith, self::seconds($response->header('X-RateLimit-Reset-After')));
            }

            return (array) $response->json();
        }

        $reason = is_int($response->json('code')) ? $response->json('code') : null;

        throw match (true) {
            $response->tooManyRequests() => $this->tooMany($response, $postsWith),
            $response->serverError() => $this->away($response),
            $response->notFound(), $response->unauthorized() => new WebhookGone("Discord answered {$response->status()} (code {$reason})."),
            default => new DiscordRefused("Discord answered {$response->status()} (code {$reason}): ".mb_substr((string) $response->json('message'), 0, 200), $reason),
        };
    }

    /**
     * Discord counts per channel, and then only this channel waits. An answer that is "global", or comes from the
     * servers in front of Discord and so is no JSON, is meant for everything this site asks.
     */
    private function tooMany(Response $response, ?Webhook $postsWith): DiscordUnavailable
    {
        $seconds = self::seconds($response->json('retry_after') ?? $response->header('Retry-After') ?: self::PAUSE_SECONDS);

        if ($response->json('global') === true || $response->json('retry_after') === null) {
            $this->pause($seconds);
        } elseif ($postsWith !== null) {
            $this->rest($postsWith, $seconds);

            return $this->nextTurn($postsWith);
        }

        return new DiscordUnavailable('Discord asks for fewer requests.', $seconds);
    }

    private function rest(Webhook $webhook, int $seconds): void
    {
        Cache::put(self::busyKey($webhook), now()->getTimestamp() + $seconds, $seconds);
    }

    /**
     * When a message that has to wait for its webhook is to come back: each a little later than the one before. If all
     * came at once, most would only be sent away again, and hold up the messages for other channels.
     */
    private function nextTurn(Webhook $webhook): DiscordUnavailable
    {
        $now = now()->getTimestamp();
        $line = "discord.line.{$webhook->id}";
        $turn = max($now + 1, (int) Cache::get(self::busyKey($webhook)), (int) Cache::get($line) + self::TURN_SECONDS);
        Cache::put($line, $turn, $turn - $now);

        return new DiscordUnavailable('Discord asks for fewer messages in this channel.', $turn - $now);
    }

    private static function busyKey(Webhook $webhook): string
    {
        return "discord.busy.{$webhook->id}";
    }

    /**
     * How long Discord wants to be left alone. It says so in seconds, with a fraction.
     */
    private static function seconds(mixed $said): int
    {
        return min(self::LONGEST_PAUSE_SECONDS, max(1, (int) ceil((float) $said)));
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
