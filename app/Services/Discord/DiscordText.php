<?php

namespace App\Services\Discord;

/**
 * Text for a message in Discord, where some characters have a meaning.
 */
final class DiscordText
{
    /**
     * Words somebody else chose, shown as they are: an underscore in a pilot's name makes nothing slanted, and nobody
     * can hide an address behind other words.
     */
    public static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\*_~`|\[\]()<>#])/', '\\\\$1', $text);
    }

    /**
     * @param  string  $address  a path on this site, or a whole address
     */
    public static function link(string $text, string $address): string
    {
        // A bracket would end the address early.
        return '['.self::plain($text).']('.strtr(self::address($address), ['(' => '%28', ')' => '%29', ' ' => '%20']).')';
    }

    public static function address(string $path): string
    {
        return str_starts_with($path, '/') ? rtrim((string) config('app.url'), '/').$path : $path;
    }
}
