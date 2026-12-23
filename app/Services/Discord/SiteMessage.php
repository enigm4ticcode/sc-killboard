<?php

namespace App\Services\Discord;

/**
 * A message as it appears in Discord: from "SC Killboard", with the site's own sign.
 */
final class SiteMessage
{
    /** The blue of the site's buttons. */
    public const int BLUE = 0x49B1FF;

    /** The green of a kill. */
    public const int GREEN = 0x4FF3A3;

    /**
     * @param  array<string, mixed>  ...$embeds
     * @return array<string, mixed>
     */
    public static function of(array ...$embeds): array
    {
        return [
            'username' => 'SC Killboard',
            'avatar_url' => DiscordText::address('/icon-512.png'),
            'embeds' => array_values($embeds),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function note(string $text): array
    {
        return self::of(['description' => $text, 'color' => self::BLUE]);
    }
}
