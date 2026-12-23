<?php

use App\Enums\AdminRole;
use App\Enums\ChannelPurpose;
use App\Enums\KillStanding;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\OnlyAdmins;
use App\Models\DiscordChannel;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use Illuminate\Routing\Route as AdminRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as DiscordUser;

/** What a sub-admin may use. Everything else under /admin is for full admins, a page that is added later too. */
const FOR_SUB_ADMINS = ['admin', 'admin.accounts.show', 'admin.accounts.ban', 'admin.accounts.unban', 'admin.kills.show'];

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
});

/**
 * Every page and every button of the admin pages, with an account, a kill and a channel that exist, so that "not found"
 * can only be about who asks.
 *
 * @return Collection<int, array{name: string, method: string, address: string}>
 */
function adminRoutes(): Collection
{
    $values = [
        'account' => User::factory()->create()->id,
        'kill' => Kill::factory()->create()->id,
        'purpose' => DiscordChannel::factory()->ofSite(ChannelPurpose::Log)->create()->purpose->value,
    ];

    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (AdminRoute $route): bool => Str::is(['admin', 'admin/*'], $route->uri())
            || str_starts_with($route->getActionName(), 'App\Http\Controllers\Admin\\'))
        ->flatMap(fn (AdminRoute $route): array => array_map(fn (string $method): array => [
            'name' => (string) $route->getName(),
            'method' => $method,
            'address' => route($route->getName(), array_intersect_key($values, array_flip($route->parameterNames())), absolute: false),
        ], array_diff($route->methods(), ['HEAD'])))
        ->values();
}

/**
 * Asks for each of them and fails with the name of the one that answers otherwise.
 *
 * @param  Collection<int, array{name: string, method: string, address: string}>  $routes
 * @param  callable(TestResponse): bool  $isRight
 */
function expectOfEach(Collection $routes, callable $isRight): void
{
    $wrong = $routes->reject(fn (array $route): bool => $isRight(test()->call($route['method'], $route['address'])));

    expect($routes)->not->toBeEmpty()->and($wrong->map(fn (array $route): string => "{$route['method']} {$route['address']}")->values()->all())->toBe([]);
}

function hasComeFromDiscord(User $user): void
{
    test()->actingAs($user)->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
}

function discordSays(User $user): void
{
    Socialite::fake('discord', (new DiscordUser)->setRaw(['id' => $user->discord_id, 'username' => $user->name])->map(['id' => $user->discord_id, 'name' => $user->name]));
}

it('sends guests to the sign-in, whatever they ask for', function (): void {
    $routes = adminRoutes();

    expect($routes->count())->toBeGreaterThan(15);
    expectOfEach($routes, fn (TestResponse $answer): bool => $answer->isRedirect(route('sign-in')));
});

it('does not exist for players, banned or not', function (bool $isBanned): void {
    $routes = adminRoutes();
    hasComeFromDiscord(User::factory()->create(['banned_at' => $isBanned ? now() : null]));

    expectOfEach($routes, fn (TestResponse $answer): bool => $answer->isNotFound() && ! str_contains((string) $answer->getContent(), 'adminMessages'));
})->with(['a player' => [false], 'a banned one' => [true]]);

it('has nothing for a sub-admin but looking people up, bans, and taking them back', function (): void {
    Queue::fake();
    $routes = adminRoutes();
    hasComeFromDiscord(User::factory()->admin(AdminRole::Sub)->create());
    [$open, $closed] = $routes->partition(fn (array $route): bool => in_array($route['name'], FOR_SUB_ADMINS, true));

    expectOfEach($closed, fn (TestResponse $answer): bool => $answer->isNotFound());
    expect($open->pluck('name')->all())->toEqualCanonicalizing(FOR_SUB_ADMINS);
    expectOfEach($open->where('method', 'GET'), fn (TestResponse $answer): bool => $answer->isOk());
    expectOfEach($open->where('method', '!=', 'GET'), fn (TestResponse $answer): bool => $answer->isRedirect() && ! $answer->isRedirect(route('sign-in.discord')));
});

it('asks an admin to come from Discord again after twelve hours, and does nothing before', function (AdminRole $role): void {
    Queue::fake();
    $routes = adminRoutes()->filter(fn (array $route): bool => $role === AdminRole::Full || in_array($route['name'], FOR_SUB_ADMINS, true));
    hasComeFromDiscord(User::factory()->admin($role)->create());

    $this->travel(12 * 60 - 1)->minutes();
    $this->get('/admin')->assertOk();

    $this->travel(2)->minutes();
    expectOfEach($routes, fn (TestResponse $answer): bool => $answer->isRedirect(route('sign-in.discord')));
    expect(Kill::query()->count())->toBe(1)->and(DiscordChannel::query()->count())->toBe(1);
})->with(AdminRole::cases());

it('comes back to the page that was asked for', function (): void {
    $admin = User::factory()->admin()->create();
    discordSays($admin);

    $this->actingAs($admin)->get('/admin/log?before=7')->assertRedirect(route('sign-in.discord'));
    $this->get('/sign-in/discord/callback?code=x')->assertRedirect(route('admin.log', ['before' => 7]));
    $this->get('/admin/log?before=7')->assertOk();
});

it('comes back to the list of users when a button was pressed too late', function (): void {
    $admin = User::factory()->admin()->create();
    $player = User::factory()->create();
    discordSays($admin);

    $this->actingAs($admin)->post("/admin/accounts/{$player->id}/ban", ['length' => '1d'])->assertRedirect(route('sign-in.discord'));
    $this->get('/sign-in/discord/callback?code=x')->assertRedirect(route('admin'));

    expect($player->fresh()->banned_at)->toBeNull();
});

it('lets the browser leave for Discord when a page of the site asked', function (): void {
    $this->actingAs(User::factory()->admin()->create());

    // Inertia follows a redirect itself, and Discord's page is none of the site's.
    $this->get('/admin/log', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', route('sign-in.discord'));
});

it('is not open to a browser that only remembers the admin', function (): void {
    $admin = User::factory()->admin()->create();
    discordSays($admin);
    $cookie = $this->get('/sign-in/discord/callback?code=x')->getCookie(Auth::guard('web')->getRecallerName());

    // The browser is opened again: the session is over, and the cookie that signs in for a long time is still there.
    $this->flushSession();
    Auth::forgetGuards();
    $this->withCookie($cookie->getName(), $cookie->getValue());

    $this->get('/account')->assertOk();
    $this->get('/admin')->assertRedirect(route('sign-in.discord'));
    $this->get('/sign-in/discord/callback?code=x')->assertRedirect(route('admin'));
    $this->get('/admin')->assertOk();
});

it('leaves an admin on the account page who cancels at Discord, and does not send them there again', function (string $answer, string $error): void {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/admin')->assertRedirect(route('sign-in.discord'));
    $this->get("/sign-in/discord/callback?{$answer}")->assertRedirect(route('account'))->assertSessionHas('error', $error);
    $this->get('/account')->assertOk();
    // Nothing remembers the admin pages any more, so the sign-in page has no way back to them either.
    $this->get('/sign-in')->assertRedirect(route('app'));
})->with([
    'cancelled' => ['error=access_denied&state=x', 'sign_in.cancelled'],
    'trouble at Discord' => ['error=server_error&state=x', 'sign_in.failed'],
]);

it('closes at once for somebody who is no longer an admin', function (): void {
    $sub = User::factory()->admin(AdminRole::Sub)->create();
    hasComeFromDiscord($sub);
    $this->get('/admin')->assertOk();

    $sub->forceFill(['admin_role' => null])->save();

    $this->get('/admin')->assertNotFound();
});

it('tells only the people who run the site that they do, and only their pages have the texts for it', function (?AdminRole $role): void {
    hasComeFromDiscord(User::factory()->state(['admin_role' => $role])->create());

    $this->get('/account')->assertInertia(fn (Page $page) => $role === null
        ? $page->missing('auth.isAdmin')->missing('adminMessages')
        : $page->where('auth.isAdmin', true)->missing('adminMessages'));

    if ($role !== null) {
        $this->get('/admin')->assertInertia(fn (Page $page) => $page
            ->component('admin/Accounts', false)
            ->where('isFull', $role === AdminRole::Full)
            ->where('adminMessages', fn (Collection $texts): bool => $texts['admin.tab.users'] === 'Users'));
    }
})->with(['a player' => [null], 'a sub-admin' => [AdminRole::Sub], 'an admin' => [AdminRole::Full]]);

it('never tells a visitor why a kill is suspicious', function (bool $isSignedIn): void {
    $vex = Player::factory()->create(['name' => 'Sample_Vex']);
    $kills = collect([
        ['standing' => KillStanding::TooMany],
        ['standing' => KillStanding::SameVictim],
        ['standing' => KillStanding::Unconfirmed, 'suspicion' => KillStanding::TooMany],
        ['standing' => KillStanding::Unconfirmed, 'suspicion' => KillStanding::SameVictim],
    ])->map(fn (array $state): Kill => Kill::factory()->for($vex, 'killer')->create($state));

    if ($isSignedIn) {
        $vex->update(['user_id' => User::factory()->create()->id]);
        $this->actingAs($vex->user);
    }

    $pages = ['/', '/kills', '/players/Sample_Vex', '/leaderboards', '/systems/Stanton', '/systems/Stanton/Daymar', '/legal', '/search?q=Sample_Vex',
        '/feedback', ...$kills->map(fn (Kill $kill): string => "/kills/{$kill->id}"), "/ships/{$kills[0]->ship->class_name}", ...($isSignedIn ? ['/account'] : [])];

    foreach ($pages as $page) {
        $props = $this->get($page)->assertOk()->inertiaProps();
        $shown = json_encode(Arr::except($props, 'messages'));

        foreach (['too_many', 'same_victim', 'suspicion', 'adminMessages'] as $secret) {
            expect(str_contains($shown, $secret))->toBeFalse("{$page} says \"{$secret}\"");
        }

        expect(array_filter(array_keys($props['messages']), fn (string $key): bool => str_starts_with($key, 'admin.')))->toBe([]);
    }

    expect($this->get("/kills/{$kills[0]->id}")->inertiaProps('kill.standing'))->toBe('suspicious');
})->with(['a guest' => [false], 'the pilot' => [true]]);
