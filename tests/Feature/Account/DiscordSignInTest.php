<?php

use App\Models\AppLink;
use App\Models\User;
use App\Services\Terms;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Inertia\Testing\AssertableInertia;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as DiscordUser;

function discordUser(array $raw = []): DiscordUser
{
    $raw = [...['id' => '200000000000000001', 'username' => 'sample.vex', 'global_name' => 'Sample Vex'], ...$raw];

    return (new DiscordUser)->setRaw($raw)->map([
        'id' => $raw['id'],
        'name' => $raw['username'],
        'nickname' => $raw['username'],
        'avatar' => 'https://cdn.discordapp.com/avatars/200000000000000001/abc.webp',
    ]);
}

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
});

it('shows the sign-in page', function (): void {
    $this->get('/sign-in')->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('SignIn', false)->where('configured', true));

    config()->set('services.discord.client_secret', null);

    $this->get('/sign-in')->assertInertia(fn (Page $page) => $page->where('configured', false));
    $this->get('/sign-in/discord')->assertRedirect(route('sign-in'))->assertSessionHas('error', 'sign_in.failed');
});

it('asks Discord for the public profile and nothing else', function (): void {
    $address = $this->get('/sign-in/discord')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

    expect($address)->toStartWith('https://discord.com/api/oauth2/authorize?')
        ->and($query['scope'])->toBe('identify')
        ->and($query['client_id'])->toBe('test-client')
        ->and($query['redirect_uri'])->toEndWith('/sign-in/discord/callback')
        ->and($query['state'])->not->toBeEmpty();
});

it('waits only a few seconds for Discord', function (): void {
    $client = (fn () => $this->getHttpClient())->call(Socialite::driver('discord'));

    expect($client->getConfig('connect_timeout'))->toBe(3)->and($client->getConfig('timeout'))->toBe(5);
});

it('creates the account on the first sign-in, once the person agrees to the terms of use', function (): void {
    Socialite::fake('discord', discordUser());
    $this->get('/sign-in');
    $before = session()->getId();

    $this->get('/sign-in/discord/callback?code=x')->assertRedirect(route('agree'));
    $this->assertGuest();
    expect(User::query()->count())->toBe(0);

    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('app'));

    $user = User::query()->sole();

    expect($user->discord_id)->toBe('200000000000000001')
        ->and($user->name)->toBe('Sample Vex')
        ->and($user->avatar)->toBe('https://cdn.discordapp.com/avatars/200000000000000001/abc.webp')
        ->and(session()->getId())->not->toBe($before);

    $this->assertAuthenticatedAs($user);
});

it('understands what Discord really sends', function (): void {
    $requests = [];
    $discord = HandlerStack::create(new MockHandler([
        new Response(200, [], json_encode(['access_token' => 'made-up', 'token_type' => 'Bearer', 'expires_in' => 604800, 'scope' => 'identify'])),
        new Response(200, [], json_encode([
            'id' => '200000000000000001', 'username' => 'sample.vex', 'global_name' => 'Sample Vex', 'discriminator' => '0', 'avatar' => '0123abcd',
        ])),
    ]));
    $discord->push(Middleware::history($requests));
    config()->set('services.discord.guzzle', ['handler' => $discord]);

    $this->withSession(['state' => 'made-up-state'])
        ->get('/sign-in/discord/callback?code=x&state=made-up-state')
        ->assertRedirect(route('agree'));
    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('app'));

    expect(User::query()->sole())
        ->discord_id->toBe('200000000000000001')
        ->name->toBe('Sample Vex')
        ->avatar->toBe('https://cdn.discordapp.com/avatars/200000000000000001/0123abcd.webp')
        ->and($requests)->toHaveCount(2);
});

it('recognizes the account on the next one', function (): void {
    $user = User::factory()->create(['discord_id' => '200000000000000001', 'name' => 'Old Name']);
    $user->createToken('Test-PC', ['report-kills']);
    Socialite::fake('discord', discordUser(['global_name' => null]));

    $this->get('/sign-in/discord/callback?code=x')->assertRedirect(route('account'));

    expect(User::query()->sole())->id->toBe($user->id)->name->toBe('sample.vex');
});

it('lets a banned person in, so that every page can tell them of the ban', function (): void {
    $user = User::factory()->create(['discord_id' => '200000000000000001']);
    $user->forceFill(['banned_at' => now(), 'banned_until' => now()->addDays(3)])->save();
    Socialite::fake('discord', discordUser());

    $this->get('/sign-in/discord/callback?code=x')->assertRedirect();

    $this->assertAuthenticatedAs($user);
    $this->get('/kills')->assertInertia(fn (AssertableInertia $page) => $page->where('auth.ban.until', $user->fresh()->banned_until->toJSON()));
});

it('returns to the PC that was being connected', function (): void {
    AppLink::query()->create([
        'device_code_hash' => str_repeat('a', 64), 'user_code' => 'KRT-4827', 'device_name' => 'Test-PC', 'expires_at' => now()->addMinutes(15),
    ]);
    Socialite::fake('discord', discordUser());

    $this->get('/connect?code=KRT-4827')->assertRedirect(route('sign-in'));
    $this->get('/sign-in')->assertOk();
    $this->get('/sign-in/discord/callback?code=x')->assertRedirect(route('agree'));
    $this->get('/agree')->assertOk();
    $this->post('/agree', ['version' => Terms::version()])->assertRedirect(route('connect', ['code' => 'KRT-4827']));
});

it('goes back to the sign-in page when Discord says no', function (string $query, string $error): void {
    $this->get("/sign-in/discord/callback?{$query}")
        ->assertRedirect(route('sign-in'))
        ->assertSessionHas('error', $error);

    $this->assertGuest();
    expect(User::query()->count())->toBe(0);
})->with([
    'cancelled' => ['error=access_denied&state=x', 'sign_in.cancelled'],
    'another error' => ['error=server_error&state=x', 'sign_in.failed'],
    'a state that is not ours' => ['code=x&state=made-up', 'sign_in.failed'],
]);

it('does not show the sign-in page to somebody who is signed in', function (): void {
    $this->actingAs(User::factory()->create())->get('/sign-in')->assertRedirect(route('app'));
});

it('signs out', function (): void {
    $this->actingAs(User::factory()->create())->post('/sign-out')->assertRedirect(route('home'));

    $this->assertGuest();
});
