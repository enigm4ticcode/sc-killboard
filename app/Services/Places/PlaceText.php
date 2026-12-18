<?php

namespace App\Services\Places;

use Illuminate\Support\Str;

/**
 * Cleans and compares the names and codes of places. They come from other people's computers and sites.
 */
final class PlaceText
{
    public const int MAX_NAME = 60;

    /** The width of the columns that hold a star system. */
    public const int MAX_SYSTEM = 32;

    /** The widths of the columns that hold codes and keys. Some letters become two or three in another form. */
    private const int MAX_CODE = 96;

    private const int MAX_KEY = 80;

    /**
     * Only letters, digits and the few signs real place names have; signs alone are no name.
     */
    public static function name(mixed $name): ?string
    {
        $name = is_string($name) ? str_replace('’', "'", $name) : '';
        $name = (string) preg_replace("/[^\p{L}\p{M}\p{N} \-'.()&#]/u", ' ', $name);
        $name = trim(mb_substr(trim((string) preg_replace('/ {2,}/', ' ', $name)), 0, self::MAX_NAME));

        return preg_match('/[\p{L}\p{N}]/u', $name) === 1 ? $name : null;
    }

    /**
     * "Stanton System" -> "Stanton".
     */
    public static function system(mixed $name): ?string
    {
        $name = trim(mb_substr((string) preg_replace('/ System$/i', '', (string) self::name($name)), 0, self::MAX_SYSTEM));

        return $name === '' ? null : $name;
    }

    /**
     * The game's own name for a place, without the number of seven digits and more that stands for one single object
     * there. A number alone is no code: the telemetry may count its levels with it, the same at every place.
     */
    public static function code(mixed $code): ?string
    {
        $code = is_string($code) ? (string) preg_replace(['/[^A-Za-z0-9_.{}-]/', '/_\d{7,}(?=_|$)/'], '', $code) : '';

        return preg_match('/[A-Za-z]/', $code) === 1 ? substr($code, 0, self::MAX_CODE) : null;
    }

    /**
     * Two names with the same key are the same name.
     */
    public static function key(string $name): string
    {
        return mb_substr(mb_strtolower($name), 0, self::MAX_KEY);
    }

    /**
     * How a name looks inside a code: "New Babbage" and "NewBabbage" -> "newbabbage".
     */
    public static function word(string $text): string
    {
        return substr((string) preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($text))), 0, self::MAX_CODE);
    }
}
