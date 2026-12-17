<?php

use App\Models\AppLink;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Page;

function appLink(array $attributes = []): AppLink
{
    return AppLink::query()->create([
        'device_code_hash' => hash('sha256', fake()->unique()->uuid()),
        'user_code' => 'KRT-4827',
        'device_name' => 'Test-PC',
        'app_version' => '1.0.0',
        'expires_at' => now()->addMinutes(15),
        ...$attributes,
    ]);
}

function connectPage(string $url, string $state, ?string $code, ?string $deviceName): void
{
    test()->get($url)->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('ConnectApp', false)
        ->where('state', $state)
        ->where('code', $code)
        ->where('deviceName', $deviceName));
}

beforeEach(fn () => $this->withoutVite());

it('asks before it connects a PC', function (string $typed): void {
    appLink();
    $this->actingAs(User::factory()->create());

    connectPage('/connect?code='.urlencode($typed), 'ask', 'KRT-4827', 'Test-PC');

    expect(AppLink::query()->sole()->approved_at)->toBeNull();
})->with(['KRT-4827', 'krt-4827', 'KRT4827', ' krt 4827 ']);

it('explains a missing, unknown or expired code', function (): void {
    appLink(['expires_at' => now()->subMinute()]);
    $this->actingAs(User::factory()->create());

    connectPage('/connect', 'missing', null, null);
    connectPage('/connect?code=---', 'missing', null, null);
    connectPage('/connect?code[]=KRT-4827', 'missing', null, null);
    connectPage('/connect?code=KRT-4827', 'expired', 'KRT-4827', null);
    connectPage('/connect?code=BCD-2345', 'expired', 'BCD-2345', null);
});

it('connects the PC when its owner approves', function (): void {
    appLink();
    $user = User::factory()->create();

    $this->actingAs($user)->post('/connect', ['code' => 'KRT-4827'])
        ->assertRedirect(route('connect', ['code' => 'KRT-4827']));

    expect(AppLink::query()->sole())->user_id->toBe($user->id)->approved_at->not->toBeNull();

    connectPage('/connect?code=KRT-4827', 'connected', 'KRT-4827', 'Test-PC');
});

it('still says connected after the app took its token', function (): void {
    appLink();
    $this->actingAs(User::factory()->create())->post('/connect', ['code' => 'KRT-4827']);
    AppLink::query()->delete();

    connectPage('/connect?code=KRT-4827', 'connected', 'KRT-4827', 'Test-PC');
});

it('takes a second press of the button as the same approval', function (): void {
    appLink();
    $this->actingAs(User::factory()->create());

    $this->post('/connect', ['code' => 'KRT-4827']);
    $approvedAt = AppLink::query()->sole()->approved_at;
    $this->travel(1)->minutes();
    $this->post('/connect', ['code' => 'KRT-4827']);

    expect(AppLink::query()->sole()->approved_at->equalTo($approvedAt))->toBeTrue();
    connectPage('/connect?code=KRT-4827', 'connected', 'KRT-4827', 'Test-PC');
});

it('never gives a PC to a second person', function (): void {
    $owner = User::factory()->create();
    appLink(['user_id' => $owner->id, 'approved_at' => now()]);

    $this->actingAs(User::factory()->create())->post('/connect', ['code' => 'KRT-4827'])
        ->assertRedirect(route('connect', ['code' => 'KRT-4827']))
        ->assertSessionMissing('status');

    expect(AppLink::query()->sole()->user_id)->toBe($owner->id);

    connectPage('/connect?code=KRT-4827', 'expired', 'KRT-4827', null);
});

it('does not approve an expired code', function (): void {
    appLink(['expires_at' => now()->subSecond()]);

    $this->actingAs(User::factory()->create())->post('/connect', ['code' => 'KRT-4827'])->assertSessionMissing('status');

    expect(AppLink::query()->sole()->approved_at)->toBeNull();
});

it('needs a code', function (): void {
    $this->actingAs(User::factory()->create())->post('/connect', [])->assertSessionHasErrors('code');
});

it('needs a signed-in person', function (): void {
    appLink();

    $this->get('/connect?code=KRT-4827')->assertRedirect(route('sign-in'));
    $this->post('/connect', ['code' => 'KRT-4827'])->assertRedirect(route('sign-in'));

    expect(AppLink::query()->sole()->approved_at)->toBeNull();
});
