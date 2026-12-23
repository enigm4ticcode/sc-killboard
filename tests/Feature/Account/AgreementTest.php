<?php

use App\Enums\AgreedIn;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditEntry;
use App\Models\TermsAgreement;
use App\Models\User;
use App\Services\AccountRemoval;
use App\Services\Terms;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as DiscordUser;

/*
| Nobody uses an account before they have agreed to the terms of use, and the database keeps the proof.
*/

beforeEach(function (): void {
    $this->withoutVite();
    $this->freezeSecond();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
});

function comesFromDiscord(string $discordId = '200000000000000001'): void
{
    Socialite::fake('discord', (new DiscordUser)->setRaw(['global_name' => 'Sample Vex'])->map(['id' => $discordId, 'name' => 'sample.vex']));
    test()->get('/sign-in/discord/callback?code=x')->assertRedirect(route('agree'));
}

it('writes down what a new person agreed to, when, where and in which language', function (): void {
    comesFromDiscord();
    $this->get('/agree')->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('Agree', false)->where('version', Terms::version())->where('state', 'new')->where('auth', null));

    $this->withUnencryptedCookie('locale', 'de')->post('/agree', ['version' => Terms::version()])->assertRedirect(route('app'));

    $user = User::query()->sole();
    $this->assertAuthenticatedAs($user);
    expect(Terms::areAgreedBy($user))->toBeTrue()
        ->and(TermsAgreement::query()->sole())
        ->user_id->toBe($user->id)->account_code->toBe($user->limitKey())->version->toBe(Terms::version())->given_in->toBe(AgreedIn::Site)
        ->app_version->toBeNull()->locale->toBe('de')->agreed_at->equalTo(now())->toBeTrue()->account_deleted_at->toBeNull();
});

it('keeps nothing of a new person who does not agree', function (): void {
    comesFromDiscord();

    $this->delete('/agree')->assertRedirect(route('home'))->assertSessionHas('status', 'agree.declined');

    $this->assertGuest();
    $this->get('/agree')->assertRedirect(route('sign-in'));
    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('sign-in'));
    expect(User::query()->count())->toBe(0)
        ->and(TermsAgreement::query()->count())->toBe(0)
        ->and(AuditEntry::query()->count())->toBe(0);
});

it('makes no account for somebody who answers much later', function (): void {
    comesFromDiscord();
    $this->travel(16)->minutes();

    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('sign-in'))->assertSessionHas('error', 'session_expired');

    expect(User::query()->count())->toBe(0);
});

it('asks nobody who has not come from Discord', function (): void {
    $this->get('/agree')->assertRedirect(route('sign-in'));
    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('sign-in'));

    expect(User::query()->count())->toBe(0);
});

it('does not count an answer to other terms', function (mixed $version, bool $isDate): void {
    comesFromDiscord();

    $answer = $this->from('/agree')->post('/agree', ['version' => $version])->assertRedirect(route('agree'));

    $isDate ? $answer->assertSessionHasNoErrors() : $answer->assertSessionHasErrors('version');
    expect(User::query()->count())->toBe(0);
})->with([
    'earlier terms' => ['2026-12-01', true],
    'later terms' => ['2999-01-01', true],
    'none' => [null, false],
    'something else' => ['yes', false],
]);

it('takes an account that has not agreed to the question, and then to where it was going', function (?string $earlier, string $state): void {
    $user = User::factory()->hasNotAgreed($earlier)->create();

    $this->actingAs($user)->get('/kills?page=2')->assertRedirect(route('agree'));
    $this->get('/agree')->assertOk()->assertInertia(fn (Page $page) => $page->where('state', $state)->where('hasGuests', false));
    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(url('/kills?page=2'));

    $this->get('/kills?page=2')->assertOk();
    $this->get('/agree')->assertRedirect(route('app'));
    expect(TermsAgreement::query()->sole()->user_id)->toBe($user->id);
})->with(['an account from before the terms' => [null, 'asked'], 'terms that have changed' => ['2026-01-01', 'changed']]);

it('lets an account do nothing before it agrees', function (string $method, string $address): void {
    $user = User::factory()->hasNotAgreed()->create();

    $this->actingAs($user)->call($method, $address)->assertRedirect(route('agree'));
})->with([
    ['GET', '/'], ['GET', '/account'], ['GET', '/app'], ['GET', '/connect?code=KRT-4827'], ['POST', '/connect'],
    ['POST', '/verify'], ['POST', '/feedback'], ['GET', '/account/discord/choose'], ['GET', '/admin'],
]);

it('leaves open what somebody needs to read the terms and to say no', function (): void {
    $user = User::factory()->hasNotAgreed()->create();
    $this->actingAs($user);

    $this->get('/terms')->assertOk();
    $this->get('/legal')->assertOk();
    $this->post('/preferences', ['locale' => 'de', 'from' => '/agree'], ['X-Inertia' => 'true'])->assertRedirect('/agree');
    $this->delete('/account')->assertRedirect(route('home'));

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
});

it('shows the public pages to everybody who is not signed in', function (string $address): void {
    $this->get($address)->assertOk();
})->with(['/', '/kills', '/leaderboards', '/app', '/terms', '/legal']);

it('signs out an account that does not agree, and leaves it as it is', function (): void {
    $user = User::factory()->hasNotAgreed()->create();

    $this->actingAs($user)->delete('/agree')->assertRedirect(route('home'));

    $this->assertGuest();
    expect($user->fresh())->not->toBeNull()->terms_version->toBeNull();
});

it('writes an answer down once, however often somebody presses', function (): void {
    $user = User::factory()->hasNotAgreed()->create();
    $this->actingAs($user);

    $this->post('/agree', ['version' => Terms::version()]);
    $this->post('/agree', ['version' => Terms::version()]);

    expect(TermsAgreement::query()->count())->toBe(1);
});

it('keeps the proof for three years after an account is deleted, and asks somebody who comes back again', function (): void {
    comesFromDiscord();
    $this->post('/agree', ['version' => Terms::version()]);
    $user = User::query()->sole();
    $code = $user->limitKey();

    app(AccountRemoval::class)->remove($user);

    expect(User::query()->count())->toBe(0)
        ->and(TermsAgreement::query()->sole())
        ->user_id->toBeNull()->account_code->toBe($code)->account_deleted_at->equalTo(now())->toBeTrue();

    $this->app['auth']->forgetGuards();
    comesFromDiscord();
    $this->post('/agree', ['version' => Terms::version()]);
    expect(TermsAgreement::query()->where('account_code', $code)->count())->toBe(2);

    $this->travel(TermsAgreement::KEEP_YEARS)->years();
    Terms::forget();
    expect(TermsAgreement::query()->count())->toBe(2);

    $this->travel(1)->days();
    Terms::forget();
    expect(TermsAgreement::query()->sole()->account_deleted_at)->toBeNull();
});

it('asks a banned person who deleted their account again when they come back', function (): void {
    $user = User::factory()->create(['discord_id' => '200000000000000001']);
    $user->forceFill(['banned_at' => now()])->save();
    app(AccountRemoval::class)->remove($user);

    expect($user->fresh())->not->toBeNull()->terms_version->toBeNull();

    comesFromDiscord();
    $this->delete('/agree');
    expect($user->fresh())->closed_at->not->toBeNull()->name->toBe('Deleted account');

    comesFromDiscord();
    $this->post('/agree', ['version' => Terms::version()]);
    expect($user->fresh())->closed_at->toBeNull()->name->toBe('Sample Vex')->isBanned()->toBeTrue()
        ->and(Terms::areAgreedBy($user->fresh()))->toBeTrue();
});

it('gives the session a new number once it waits for an answer, so that nobody else can give it', function (): void {
    $this->get('/sign-in');
    $before = session()->getId();
    $this->withCookie(config('session.cookie'), $before)->get('/sign-in');
    expect(session()->getId())->toBe($before);

    comesFromDiscord();

    expect(session()->getId())->not->toBe($before);
});

/**
 * @return array<string, string> what a page of the site sends along, unlike a browser that opens an address
 */
function fromAPage(): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
}

it('goes where the person was going, whatever another tab asks for in the meantime', function (array $headers): void {
    $this->actingAs(User::factory()->hasNotAgreed()->create());
    $this->get('/connect?code=KRT-4827')->assertRedirect(route('agree'));

    $this->get('/app', [...fromAPage(), ...$headers])->assertRedirect(route('agree'));

    $this->flushHeaders()->post('/agree', ['version' => Terms::version()])->assertRedirect(url('/connect?code=KRT-4827'));
})->with([
    'a page that looks for news' => [['X-Inertia-Partial-Component' => 'AppPage', 'X-Inertia-Partial-Data' => 'progress']],
    'a page that is fetched early' => [['Purpose' => 'prefetch']],
]);

it('reaches Discord from the button "I agree" when somebody was about to choose a channel', function (): void {
    $this->actingAs(User::factory()->hasNotAgreed()->create());
    $this->get('/account/discord/choose')->assertRedirect(route('agree'));
    $this->post('/agree', ['version' => Terms::version()], fromAPage())->assertRedirect(route('account.discord.choose'));

    $answer = $this->get('/account/discord/choose', fromAPage())->assertConflict();
    expect($answer->headers->get('X-Inertia-Location'))->toStartWith('https://discord.com/oauth2/authorize?');
});

it('means the account chosen at Discord, not the one that was signed in', function (): void {
    $this->actingAs(User::factory()->create());

    comesFromDiscord('200000000000000002');

    $this->assertGuest();
    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('app'));
    expect(auth()->user()->discord_id)->toBe('200000000000000002');
});
