<?php

namespace App\Support;

use MessageFormatter;
use NumberFormatter;

/**
 * The texts for the people who run the site (lang/<locale>/admin.php), in the language of the page they are on, or in
 * that of a channel in Discord. The pages get them all as "adminMessages"; every other visitor gets none of them.
 */
final class AdminText
{
    /**
     * Every text under the key the pages use: "admin.users.search".
     *
     * @return array<string, string>
     */
    public static function all(string $locale): array
    {
        $texts = array_replace((array) trans('admin', locale: 'en'), (array) trans('admin', locale: $locale));

        return array_combine(array_map(fn (string $key): string => "admin.{$key}", array_keys($texts)), $texts);
    }

    /**
     * @param  array<string, string|int>  $params
     */
    public static function say(string $key, array $params = [], ?string $locale = null): string
    {
        $filled = [];

        foreach ($params as $name => $value) {
            $filled['{'.$name.'}'] = (string) $value;
        }

        return strtr((string) trans("admin.{$key}", locale: $locale), $filled);
    }

    /**
     * A counted text, in the plural form the language has for this number.
     *
     * @param  array<string, string|int>  $params
     */
    public static function count(string $key, int $count, array $params = [], ?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        // A text this language does not have is the English one, and English has other plural forms.
        $locale = trans()->has("admin.{$key}.other", $locale, fallback: false) ? $locale : 'en';
        $form = (string) MessageFormatter::formatMessage(
            $locale, '{0, plural, zero{zero} one{one} two{two} few{few} many{many} other{other}}', [$count],
        );

        return self::say(
            trans()->has("admin.{$key}.{$form}", $locale, fallback: false) ? "{$key}.{$form}" : "{$key}.other",
            ['count' => (string) new NumberFormatter($locale, NumberFormatter::DECIMAL)->format($count), ...$params],
            $locale,
        );
    }
}
