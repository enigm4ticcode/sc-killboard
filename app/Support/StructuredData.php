<?php

namespace App\Support;

use App\Models\Kill;

/**
 * What a page tells search engines about itself in their own format (schema.org, as JSON-LD). The page template
 * prints it into full page loads only (resources/views/app.blade.php); a search engine never asks for anything else.
 */
final class StructuredData
{
    /** The same name the browser tab and the link previews show (resources/js/components/PageHead.vue). */
    private const string SITE_NAME = 'SC Killboard';

    /** What people type who do not know the short name. */
    private const string ALTERNATE_NAME = 'Star Citizen Killboard';

    /**
     * The site itself, for the front page: the name search engines show above its results.
     *
     * @return array<string, string>
     */
    public static function website(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => self::SITE_NAME,
            'alternateName' => self::ALTERNATE_NAME,
            'url' => self::address('/'),
            'author' => ['@type' => 'Person', 'name' => config('killboard.author.name'), 'url' => config('killboard.author.url')],
            'inLanguage' => app()->getLocale(),
        ];
    }

    /**
     * The way from the front page to this page, which search engines show in place of the bare address.
     *
     * @param  array{0: string, 1: string}  ...$steps  the name and the address of each page after the front page
     * @return array<string, mixed>
     */
    public static function breadcrumbs(array ...$steps): array
    {
        $items = [];

        foreach ([[self::SITE_NAME, '/'], ...$steps] as $index => [$name, $path]) {
            $items[] = ['@type' => 'ListItem', 'position' => $index + 1, 'name' => $name, 'item' => self::address($path)];
        }

        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /**
     * One kill in a few words of the visitor's language, or another one, the same ones its page has as its title.
     */
    public static function killName(Kill $kill, ?string $locale = null): string
    {
        $unknown = self::text('pilot.unknown', $locale);

        return strtr(self::text($kill->victim === null ? 'kill.sentence_unknown' : 'kill.title', $locale), [
            '{killer}' => $kill->killer->name ?? $unknown,
            '{victim}' => $kill->victim->name ?? $unknown,
            '{ship}' => $kill->ship->name,
        ]);
    }

    /**
     * A text of the site (lang/<locale>/site.php), in English where the language has none.
     */
    public static function text(string $key, ?string $locale = null): string
    {
        return (string) __("site.{$key}", locale: $locale);
    }

    /**
     * The site's own address, whichever address the request came to.
     */
    private static function address(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
