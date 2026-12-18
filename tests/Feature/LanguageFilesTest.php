<?php

/**
 * @return array<string, string>
 */
function siteTexts(string $locale): array
{
    return require lang_path("{$locale}/site.php");
}

/**
 * @return list<string>
 */
function placeholdersIn(string $text): array
{
    preg_match_all('/\{\w+\}/', $text, $matches);
    $placeholders = array_unique($matches[0]);
    sort($placeholders);

    return $placeholders;
}

/**
 * "kills.one" and "kills.many" are forms of the one counted text "kills".
 */
function withoutPluralForm(string $key): string
{
    return preg_replace('/\.(zero|one|two|few|many|other)$/', '', $key);
}

/** The plural forms each language can produce for whole numbers (Unicode CLDR). */
const PLURAL_FORMS = [
    'en' => ['one', 'other'],
    'de' => ['one', 'other'],
    'es' => ['one', 'many', 'other'],
    'fr' => ['one', 'many', 'other'],
    'ko' => ['other'],
    'ru' => ['few', 'many', 'one', 'other'],
    'uk' => ['few', 'many', 'one', 'other'],
    'zh-CN' => ['other'],
    'zh-TW' => ['other'],
];

dataset('locales', array_keys(PLURAL_FORMS));

it('covers every language the site offers', function () {
    expect(array_keys(config('killboard.locales')))->toEqualCanonicalizing(array_keys(PLURAL_FORMS));
});

it('has every text, and nothing left over', function (string $locale) {
    $expected = array_unique(array_map(withoutPluralForm(...), array_keys(siteTexts('en'))));
    $actual = array_unique(array_map(withoutPluralForm(...), array_keys(siteTexts($locale))));

    expect(array_values(array_diff($expected, $actual)))->toBe([])
        ->and(array_values(array_diff($actual, $expected)))->toBe([]);
})->with('locales');

it('keeps the placeholders of every text', function (string $locale) {
    $english = [];

    foreach (siteTexts('en') as $key => $text) {
        $english[withoutPluralForm($key)] = placeholdersIn($text);
    }

    foreach (siteTexts($locale) as $key => $text) {
        expect(placeholdersIn($text))->toBe($english[withoutPluralForm($key)], "{$locale}: {$key}");
    }
})->with('locales');

it('has the plural forms the language needs', function (string $locale) {
    $texts = siteTexts($locale);
    $counted = array_unique(array_map(
        withoutPluralForm(...),
        array_filter(array_keys(siteTexts('en')), fn (string $key): bool => str_ends_with($key, '.other')),
    ));

    foreach ($counted as $key) {
        foreach (PLURAL_FORMS[$locale] as $form) {
            // "many" in Spanish and French only starts at a million, where the page falls back to "other".
            if ($form === 'many' && in_array($locale, ['es', 'fr'], true)) {
                continue;
            }

            expect($texts)->toHaveKey("{$key}.{$form}");
        }
    }
})->with('locales');

it('starts the headline with the killer, whose name is set large on a line of its own', function (string $locale) {
    expect(siteTexts($locale)['home.latest'])->toStartWith('{killer}')
        ->and(siteTexts($locale)['home.latest_unknown'])->toStartWith('{killer}');
})->with('locales');
