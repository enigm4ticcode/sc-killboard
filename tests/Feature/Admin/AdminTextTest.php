<?php

use App\Enums\AuditAction;
use App\Enums\FeedbackKind;
use App\Http\Middleware\OnlyAdmins;
use App\Http\Middleware\SetLocale;
use App\Models\AuditEntry;
use App\Models\Feedback;
use App\Models\Player;
use App\Models\User;
use App\Services\Discord\FeedbackMessage;
use App\Support\AdminText;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Page;

it('gives the admin pages their texts in the language of the page', function (string $locale): void {
    $this->withoutVite();
    $user = User::factory()->create(['name' => 'Forger']);
    AuditEntry::query()->create(['action' => AuditAction::AccountUnbanned, 'account_id' => $user->id]);
    $texts = require lang_path("{$locale}/admin.php");
    $this->actingAs(User::factory()->admin()->create())->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()])
        ->withUnencryptedCookie(SetLocale::COOKIE, $locale);

    $this->get('/admin/log')->assertInertia(fn (Page $page) => $page
        ->where('locale', $locale)
        ->where('adminMessages', fn (Collection $messages): bool => $messages['admin.tab.users'] === $texts['tab.users'] && $messages['admin.ban.yes'] === $texts['ban.yes'])
        ->where('entries.0.text', $texts['did.account.unbanned'])->where('entries.0.by', $texts['log.command']));
    $this->post("/admin/accounts/{$user->id}/ban", ['length' => 'forever'])
        ->assertSessionHas('notice', str_replace('{name}', 'Forger', $texts['notice.banned']).' '.$texts['notice.pages_follow']);
    $this->get('/admin/log')->assertInertia(fn (Page $page) => $page->where('entries.0.text', $texts['did.account.banned_forever']));
})->with(['en', 'de', 'es', 'fr', 'ko', 'ru', 'uk', 'zh-CN', 'zh-TW']);

it('takes the plural form the language has for a number', function (string $locale, int $count, string $form, string $written): void {
    $text = (require lang_path("{$locale}/admin.php"))["did.kills.removed.{$form}"];

    expect(AdminText::count('did.kills.removed', $count, locale: $locale))->toBe(str_replace('{count}', $written, $text));
})->with([
    ['en', 1, 'one', '1'], ['en', 0, 'other', '0'], ['en', 2, 'other', '2'], ['en', 1234, 'other', '1,234'],
    ['ru', 1, 'one', '1'], ['ru', 2, 'few', '2'], ['ru', 5, 'many', '5'], ['ru', 11, 'many', '11'], ['ru', 21, 'one', '21'], ['ru', 22, 'few', '22'],
    ['uk', 3, 'few', '3'], ['uk', 12, 'many', '12'], ['uk', 101, 'one', '101'],
    ['de', 1, 'one', '1'], ['de', 1234, 'other', '1.234'], ['fr', 0, 'one', '0'], ['ko', 1, 'other', '1'], ['zh-CN', 1, 'other', '1'], ['zh-TW', 2, 'other', '2'],
]);

it('is English where a text or a whole language is missing, with the plural forms of English', function (string $locale): void {
    // Read first, or the added ones would be all there are.
    trans('admin', locale: 'en');
    app('translator')->addLines(['admin.only_english' => 'Only for {name}', 'admin.only_counted.one' => '{count} thing', 'admin.only_counted.other' => '{count} things'], 'en');

    expect(AdminText::say('only_english', ['name' => 'Vex'], $locale))->toBe('Only for Vex')
        ->and(array_map(fn (int $count): string => AdminText::count('only_counted', $count, locale: $locale), [1, 2, 5, 21]))->toBe(['1 thing', '2 things', '5 things', '21 things']);
})->with(['a text that Russian lacks' => 'ru', 'a language the site does not have' => 'xx']);

it('has every English text for a language the site does not have', function (): void {
    expect(AdminText::all('xx'))->toBe(AdminText::all('en'))->toHaveKey('admin.tab.users', 'Users');
});

it('fills in what somebody is called as it is, whatever that looks like', function (): void {
    expect(AdminText::say('log.by', ['name' => '{number} :name', 'number' => '7'], 'en'))->toBe('by {number} :name');
});

it('has the words for everything in a message about feedback', function (FeedbackKind $kind): void {
    $user = User::factory()->has(Player::factory())->create();
    $message = json_encode(FeedbackMessage::of(Feedback::factory()->for($user)->create(['kind' => $kind])->load('user.players'), 'en'));

    expect($message)->not->toContain('admin.')->toContain('Pilots')->toContain('Browser');
})->with(FeedbackKind::cases());
