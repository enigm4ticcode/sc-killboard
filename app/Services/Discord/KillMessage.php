<?php

namespace App\Services\Discord;

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Support\Present;
use App\Support\StructuredData;
use Illuminate\Support\Str;

/**
 * Kills as a player's channel in Discord shows them, each as a small card: what happened, where and when, the picture
 * of the destroyed ship, and both sides beside each other. Every name leads to its page on the board: the kill itself, both
 * pilots, their organizations, both ships, the place and the star system. Beside the pilots and organizations is a
 * second link, to their page at RSI.
 *
 * It says nothing about how the board counts a kill. Most are unconfirmed when they are new, and whatever else the
 * site makes of one is on its page.
 */
final class KillMessage
{
    /**
     * Discord takes 6000 characters in a message, addresses included. This many kills stay below that with the longest
     * names there can be, and one more does not.
     */
    public const int MOST = 2;

    private const string RSI = 'https://robertsspaceindustries.com/en';

    /**
     * @param  iterable<Kill>  $kills  with Board::KILL_RELATIONS loaded
     * @return array<string, mixed>
     */
    public static function of(iterable $kills, string $locale): array
    {
        $embeds = [];

        foreach ($kills as $kill) {
            $embeds[] = self::embed($kill, $locale);
        }

        return SiteMessage::of(...$embeds);
    }

    /**
     * @return array<string, mixed>
     */
    private static function embed(Kill $kill, string $locale): array
    {
        $text = fn (string $key): string => (string) trans("site.{$key}", locale: $locale);
        $shown = Present::kill($kill);

        return array_filter([
            'title' => Str::limit(DiscordText::plain(StructuredData::killName($kill, $locale)), 250),
            'url' => DiscordText::address($shown['url']),
            // Discord writes date and time in the language and the time zone of whoever reads it.
            'description' => self::place($kill, $text)."\n<t:{$kill->destroyed_at->getTimestamp()}:f>",
            'color' => SiteMessage::GREEN,
            'thumbnail' => $shown['ship']['image'] === null ? null : ['url' => DiscordText::address($shown['ship']['image']['large'])],
            'fields' => [
                self::side($text, 'table.killer', $kill->killer, $kill->killerShip),
                self::side($text, 'table.victim', $kill->victim, $kill->ship),
            ],
            'footer' => $shown['testServer'] === null ? null : ['text' => strtr($text('kill.test_server'), ['{name}' => $shown['testServer']])],
        ]);
    }

    /**
     * One pilot with their ship and their organization. The two sides stand beside each other.
     *
     * @param  callable(string): string  $text
     * @return array{name: string, value: string, inline: true}
     */
    private static function side(callable $text, string $label, ?Player $pilot, ?Ship $ship): array
    {
        return ['name' => $text($label), 'inline' => true, 'value' => implode("\n", array_filter([
            self::pilot($pilot, $text('pilot.unknown')),
            $ship === null ? null : self::ship($ship),
            self::organization($pilot?->organization),
        ]))];
    }

    private static function pilot(?Player $pilot, string $unknown): string
    {
        return $pilot === null ? "**{$unknown}**" : self::withRsi(
            '**'.DiscordText::link($pilot->name, route('players.show', $pilot->name, absolute: false)).'**', 'citizens', $pilot->name,
        );
    }

    private static function organization(?Organization $organization): ?string
    {
        return $organization === null ? null : self::withRsi(DiscordText::link(
            Str::limit($organization->name, 60), route('organizations.show', $organization->spectrum_id, absolute: false),
        ), 'orgs', $organization->spectrum_id);
    }

    private static function withRsi(string $link, string $kind, string $name): string
    {
        return $link.' ('.DiscordText::link('RSI', self::RSI."/{$kind}/".rawurlencode($name)).')';
    }

    private static function ship(Ship $ship): string
    {
        return DiscordText::link(Str::limit($ship->name, 60), Present::ship($ship)['url']);
    }

    /**
     * @param  callable(string): string  $text
     */
    private static function place(Kill $kill, callable $text): string
    {
        $system = $kill->system === null ? null : DiscordText::link($kill->system, (string) Present::placeUrl($kill->system));

        if ($kill->place === null) {
            return $system === null ? $text('place.unknown') : strtr($text('place.in'), ['{system}' => $system]);
        }

        $address = $kill->system === null ? null : Present::placeUrl($kill->system, $kill->place);
        $place = $address === null ? DiscordText::plain($kill->place) : DiscordText::link(Str::limit($kill->place, 80), $address);

        return $system === null || $kill->place === $kill->system
            ? strtr($text('place.near'), ['{place}' => $place])
            : strtr($text('place.near_in'), ['{place}' => $place, '{system}' => $system]);
    }
}
