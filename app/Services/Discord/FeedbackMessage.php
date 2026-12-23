<?php

namespace App\Services\Discord;

use App\Enums\FeedbackKind;
use App\Models\Feedback;
use App\Models\Player;
use App\Support\AdminText;
use Illuminate\Support\Str;

/**
 * What somebody reported, as the first message of a thread of its own in the owner's forum in Discord.
 */
final class FeedbackMessage
{
    private const int THREAD_NAME = 100;

    /** Characters Discord takes in a description, and in everything a message says together, addresses included. */
    private const int DESCRIPTION = 4096;

    private const int EVERYTHING = 6000;

    /**
     * @param  Feedback  $feedback  with "user.players" loaded
     * @param  string|null  $locale  the language of whoever chose the forum
     * @return array<string, mixed>
     */
    public static function of(Feedback $feedback, ?string $locale = null): array
    {
        $text = fn (string $key): string => AdminText::say("post.{$key}", locale: $locale);
        $kind = $text($feedback->kind === FeedbackKind::Bug ? 'bug' : 'idea');
        $person = $feedback->user;
        $pilots = $person->players->map(fn (Player $pilot): string => DiscordText::link($pilot->name, route('players.show', $pilot->name, absolute: false)));

        $fields = array_filter([
            // The number shows the person's name in Discord, and a click on it opens a conversation with them.
            $text('from') => DiscordText::plain($person->name)." (<@{$person->discord_id}>)",
            $text('account') => DiscordText::link((string) $person->id, "/admin/accounts/{$person->id}"),
            $text('pilots') => $pilots->take(5)->implode(', '),
            $text('page') => $feedback->page === null ? null : DiscordText::link(Str::limit($feedback->page, 100), $feedback->page),
            $text('app') => $feedback->app_version,
            $text('browser') => $feedback->browser === null ? null : DiscordText::plain($feedback->browser),
        ]);
        $fields = array_map(fn (string $value): string => mb_substr($value, 0, 1000), $fields);
        $number = AdminText::say('post.number', ['number' => $feedback->id], $locale);
        // A long text full of signs that have a meaning in Discord gets longer than Discord takes, and a message it
        // refuses would hold up all that follow. The end is cut off then; the admin pages have the whole text.
        $room = self::EVERYTHING - mb_strlen(implode('', [...array_keys($fields), ...array_values($fields), $number]));

        return [
            'thread_name' => Str::limit("{$kind}: ".Str::squish($feedback->text), self::THREAD_NAME - 1, '…'),
            ...SiteMessage::of([
                'description' => mb_substr(DiscordText::plain($feedback->text), 0, min(self::DESCRIPTION, $room)),
                'color' => SiteMessage::BLUE,
                'timestamp' => $feedback->created_at->toJSON(),
                'fields' => array_map(
                    fn (string $name, string $value): array => ['name' => $name, 'value' => $value, 'inline' => $name !== $text('browser')],
                    array_keys($fields), $fields,
                ),
                'footer' => ['text' => $number],
            ]),
        ];
    }

    /**
     * The same without a word of what somebody wrote, for when Discord does not take it.
     *
     * @return array<string, mixed>
     */
    public static function withoutText(Feedback $feedback, ?string $locale = null): array
    {
        return [
            'thread_name' => AdminText::say('post.number', ['number' => $feedback->id], $locale),
            ...SiteMessage::note(AdminText::say('post.withheld', locale: $locale).' '
                .DiscordText::link(AdminText::say('tab.feedback', locale: $locale), route('admin.feedback', absolute: false))),
        ];
    }
}
