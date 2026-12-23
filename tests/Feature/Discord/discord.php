<?php

use App\Models\DiscordChannel;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;

/*
| A made-up Discord for the tests in this folder. Every request to it is answered here; none leaves the computer.
*/

/** The webhook Discord makes when somebody has chosen a channel. */
const CHOSEN_WEBHOOK = [
    'id' => '300000000000000001',
    'token' => 'made-up-secret_of-the-chosen-channel-0123456789abcdefghijklmnopqrstuv',
    'guild_id' => '400000000000000001',
    'channel_id' => '500000000000000001',
];

/** A name somebody chose to do mischief with in Discord: every kind of markup, a hidden address and mentions. */
const MISCHIEVOUS_NAME = '*F* [s](http://evil.example) <@2> @here ||x|| `y` ~~z~~ > #_q_\\';

/**
 * Answers for Discord. What is not given is answered the way Discord does when all is well.
 *
 * @param  PromiseInterface|ResponseSequence|Closure(Request): mixed|null  $post  for a message
 * @param  PromiseInterface|ResponseSequence|Closure(Request): mixed|null  $delete  for the end of a webhook
 * @param  PromiseInterface|ResponseSequence|Closure(Request): mixed|null  $choice  for the question which channel was chosen
 */
function fakeDiscord(
    PromiseInterface|ResponseSequence|Closure|null $post = null,
    PromiseInterface|ResponseSequence|Closure|null $delete = null,
    PromiseInterface|ResponseSequence|Closure|null $choice = null,
): void {
    $say = fn (mixed $answer, Request $request, mixed $usual): mixed => is_callable($answer) ? $answer($request) : $answer ?? $usual;

    Http::fake([
        'https://discord.com/api/v10/oauth2/token' => fn (Request $request): mixed => $say($choice, $request, Http::response([
            'token_type' => 'Bearer', 'access_token' => 'made-up', 'scope' => 'webhook.incoming', 'expires_in' => 604800, 'webhook' => ['type' => 1, ...CHOSEN_WEBHOOK],
        ])),
        'https://discord.com/api/v10/webhooks/*' => fn (Request $request): mixed => $request->method() === 'DELETE'
            ? $say($delete, $request, Http::response(null, 204))
            : $say($post, $request, Http::response(['id' => '600000000000000001', 'channel_id' => '700000000000000001'])),
    ]);
}

/**
 * The messages that were sent to Discord, in this order.
 *
 * @return list<array<string, mixed>>
 */
function messagesTo(?DiscordChannel $channel = null): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST'
        && str_starts_with($request->url(), $channel === null ? 'https://discord.com/api/v10/webhooks/' : $channel->webhook()->address()))
        ->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}

/**
 * Every piece of text a reader of the message sees, by where it is.
 *
 * @param  array<string, mixed>  $message
 * @return array<string, string>
 */
function textsIn(array $message): array
{
    $texts = [];

    foreach ($message['embeds'] as $number => $embed) {
        $texts["{$number} title"] = $embed['title'] ?? '';
        $texts["{$number} description"] = $embed['description'] ?? '';
        $texts["{$number} footer"] = $embed['footer']['text'] ?? '';

        foreach ($embed['fields'] ?? [] as $field) {
            $texts["{$number} {$field['name']}"] = $field['value'];
        }
    }

    return array_filter($texts);
}

/**
 * The links in a text the way Discord reads them, as "words" => "address". The words are without the signs that keep
 * Discord from reading markup in them.
 *
 * @return array<string, string>
 */
function linksIn(string $text): array
{
    preg_match_all('/(?<!\\\\)\[((?:\\\\.|[^\\\\\[\]])+)\]\(([^()\s]+)\)/u', $text, $links, PREG_SET_ORDER);

    return array_combine(array_map(fn (array $link): string => asShown($link[1]), $links), array_column($links, 2));
}

/**
 * A text without links as Discord shows it: a sign with a backslash in front is only a sign.
 */
function asShown(string $text): string
{
    return preg_replace('/\\\\([^A-Za-z0-9\s])/', '$1', $text);
}

/**
 * What is left of a text for Discord to read as markup, besides links.
 */
function markupIn(string $text): string
{
    $text = preg_replace(['/(?<!\\\\)\[(?:\\\\.|[^\\\\\[\]])+\]\([^()\s]+\)/u', '/\\\\[^A-Za-z0-9\s]/'], '', $text);

    return preg_replace('/[^\\\\*_~`|<>\[\]#]/u', '', $text);
}

/**
 * Discord refuses a message that is over one of these.
 *
 * @see https://docs.discord.com/developers/resources/message#embed-object-embed-limits
 *
 * @param  array<string, mixed>  $message
 */
function expectDiscordTakes(array $message): void
{
    $all = 0;

    expect(count($message['embeds']))->toBeLessThanOrEqual(10)
        ->and(mb_strlen($message['thread_name'] ?? 'none'))->toBeLessThanOrEqual(100);

    foreach ($message['embeds'] as $embed) {
        expect(mb_strlen($embed['title'] ?? ''))->toBeLessThanOrEqual(256)
            ->and(mb_strlen($embed['description'] ?? ''))->toBeLessThanOrEqual(4096)
            ->and(mb_strlen($embed['footer']['text'] ?? ''))->toBeLessThanOrEqual(2048);
        $all += mb_strlen(($embed['title'] ?? '').($embed['description'] ?? '').($embed['footer']['text'] ?? ''));

        foreach ($embed['fields'] ?? [] as $field) {
            expect(mb_strlen($field['name']))->toBeBetween(1, 256)->and(mb_strlen($field['value']))->toBeBetween(1, 1024);
            $all += mb_strlen($field['name'].$field['value']);
        }
    }

    expect($all)->toBeLessThanOrEqual(6000);
}
