<?php

use App\Enums\AdminRole;
use App\Enums\BanLength;
use App\Enums\FeedbackKind;
use App\Enums\HoldDelay;
use App\Services\Terms;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/**
 * @param  string  $file  "site", "admin" for the texts that only the people who run the site get, or "terms" for the terms of use
 * @return array<string, string>
 */
function languageFile(string $locale, string $file = 'site'): array
{
    return require lang_path("{$locale}/{$file}.php");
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

/** Languages in which the form "one" is for a single thing, so that a text can say "this kill" and leave out the number. */
const ONE_IS_ONE = ['en', 'de', 'es', 'fr'];

dataset('locales', array_keys(PLURAL_FORMS));
dataset('files', ['site', 'admin', 'terms']);

it('covers every language the site offers', function () {
    expect(array_keys(config('killboard.locales')))->toEqualCanonicalizing(array_keys(PLURAL_FORMS));
});

it('has every text, and nothing left over', function (string $locale, string $file) {
    $expected = array_unique(array_map(withoutPluralForm(...), array_keys(languageFile('en', $file))));
    $actual = array_unique(array_map(withoutPluralForm(...), array_keys(languageFile($locale, $file))));

    expect(array_values(array_diff($expected, $actual)))->toBe([])
        ->and(array_values(array_diff($actual, $expected)))->toBe([]);
})->with('locales')->with('files');

it('leaves no text empty', function (string $locale, string $file) {
    expect(array_keys(array_filter(languageFile($locale, $file), fn (string $text): bool => trim($text) === '')))->toBe([]);
})->with('locales')->with('files');

it('keeps the placeholders of every text', function (string $locale, string $file) {
    $english = [];

    foreach (languageFile('en', $file) as $key => $text) {
        // The form "other" comes last.
        $english[withoutPluralForm($key)] = placeholdersIn($text);
    }

    foreach (languageFile($locale, $file) as $key => $text) {
        $expected = $english[withoutPluralForm($key)];
        $actual = placeholdersIn($text);

        if (str_ends_with($key, '.one') && in_array($locale, ONE_IS_ONE, true)) {
            $expected = array_values(array_diff($expected, ['{count}']));
            $actual = array_values(array_diff($actual, ['{count}']));
        }

        expect($actual)->toBe($expected, "{$locale}: {$key}");
    }
})->with('locales')->with('files');

it('has the plural forms the language needs', function (string $locale, string $file) {
    $texts = languageFile($locale, $file);
    $counted = array_unique(array_map(
        withoutPluralForm(...),
        array_filter(array_keys(languageFile('en', $file)), fn (string $key): bool => str_ends_with($key, '.other')),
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
})->with('locales')->with(['site', 'admin']);

it('has the texts of every chapter the terms of use show', function (): void {
    preg_match_all("/\['(\w+)', (\d+)\]/", File::get(resource_path('js/pages/Terms.vue')), $chapters, PREG_SET_ORDER);
    $shown = collect($chapters)->flatMap(fn (array $chapter): array => [
        $chapter[1],
        ...array_map(fn (int $number): string => "{$chapter[1]}_{$number}", range(1, (int) $chapter[2])),
    ]);

    expect($shown->all())->toEqualCanonicalizing(array_values(array_filter(
        array_keys(languageFile('en', 'terms')),
        fn (string $key): bool => ! in_array($key, ['title', 'description', 'updated'], true) && ! str_starts_with($key, 'promise_'),
    )));
});

it('dates the terms of use as the version that everybody agrees to', function (string $locale): void {
    $version = Date::parse(Terms::version());

    expect(languageFile($locale, 'terms')['updated'])->toContain((string) $version->day, (string) $version->year)
        ->and(languageFile('en', 'terms')['updated'])->toBe('Last updated: '.$version->format('F j, Y'));
})->with('locales');

it('names the chapters that also count without an account as their headings do', function (string $locale): void {
    $terms = languageFile($locale, 'terms');

    expect($terms['agree_2'])->toContain($terms['fair'], $terms['guarantee'], $terms['liability'], $terms['law']);
})->with('locales');

it('names the button that somebody agrees with', function (string $locale): void {
    $texts = languageFile($locale);

    expect($texts['agree.statement'])->toContain($texts['agree.yes']);
})->with('locales');

it('has the app name the button that connects it as the page does', function (string $locale): void {
    $app = File::json(base_path("windows-app/frontend/src/texts/{$locale}.json"));

    expect($app['connect.compare'])->toContain(languageFile($locale)['connect.button']);
})->with('locales');

it('starts the headline with the killer, whose name is set large on a line of its own', function (string $locale) {
    expect(languageFile($locale)['home.latest'])->toStartWith('{killer}')
        ->and(languageFile($locale)['home.latest_unknown'])->toStartWith('{killer}');
})->with('locales');

/**
 * The keys that are missing in the English texts of the admin pages. A counted text has one for every plural form.
 *
 * @param  iterable<string>  $keys  without "admin."
 * @return list<string>
 */
function missingAdminTexts(iterable $keys): array
{
    $texts = languageFile('en', 'admin');

    return collect($keys)->unique()->reject(fn (string $key): bool => isset($texts[$key]) || isset($texts["{$key}.other"]))->sort()->values()->all();
}

it('has every text the admin pages ask for', function () {
    $code = collect(File::allFiles(resource_path('js')))->map(fn (SplFileInfo $file): string => $file->getContents())->implode("\n");
    // Keys whose end the page puts together, and every end they can have.
    $ends = [
        'account.' => array_column(AdminRole::cases(), 'value'),
        'delay.' => array_column(HoldDelay::cases(), 'value'),
        'feedback.' => array_column(FeedbackKind::cases(), 'value'),
        'length.' => array_column(BanLength::cases(), 'value'),
        'role.' => array_column(AdminRole::cases(), 'value'),
        'users.' => ['all', 'suspicious', 'banned', 'protected', 'admins'],
        'users.missing_' => ['feedback', 'log', 'both'],
        'users.none_' => ['all', 'suspicious', 'banned', 'protected', 'admins'],
    ];
    preg_match_all('/([\'"`])admin\.([\w.]+)\1/', $code, $whole);
    preg_match_all('/`admin\.([\w.]+)\$\{/', $code, $begun);

    expect(count($whole[2]))->toBeGreaterThan(50)
        ->and(missingAdminTexts($whole[2]))->toBe([])
        // A new one here needs a line above.
        ->and(array_values(array_unique($begun[1])))->toEqualCanonicalizing(array_keys($ends))
        ->and(missingAdminTexts(collect($ends)->flatMap(fn (array $ends, string $begin): array => array_map(fn (string $end): string => $begin.$end, $ends))))->toBe([]);
});

/**
 * The first argument of every call of AdminText in this code: the key, or how it is chosen.
 *
 * @return list<string>
 */
function adminTextArguments(string $code): array
{
    preg_match_all('/AdminText::(?:say|count)\(/', $code, $calls, PREG_OFFSET_CAPTURE);

    return array_map(function (array $call) use ($code): string {
        $start = $call[1] + strlen($call[0]);

        for ($at = $start, $depth = 0; $depth > 0 || ! in_array($code[$at], [',', ')'], true); $at++) {
            $depth += match ($code[$at]) {
                '(', '[', '{' => 1,
                ')', ']', '}' => -1,
                default => 0,
            };
        }

        return substr($code, $start, $at - $start);
    }, $calls[0]);
}

it('has every text of the admin pages that the server asks for', function () {
    $arguments = collect(File::allFiles(app_path()))->flatMap(fn (SplFileInfo $file): array => adminTextArguments($file->getContents()));
    // Keys that are put together have tests of their own: AuditLogTest and AdminTextTest.
    $keys = $arguments->flatMap(function (string $argument): array {
        preg_match_all("/'(\w+(?:\.\w+)+)'/", $argument, $keys);

        return $keys[1];
    });

    expect($arguments->count())->toBeGreaterThan(40)
        ->and($keys->count())->toBeGreaterThan(40)->and($keys)->toContain('kill.from_witness', 'notice.kill_was_gone', 'did.kills.removed')
        ->and(missingAdminTexts($keys))->toBe([]);
});
