<?php

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Enums\HoldDelay;
use App\Http\Middleware\OnlyAdmins;
use App\Models\AuditEntry;
use App\Models\Kill;
use App\Models\Player;
use App\Models\Protection;
use App\Models\User;
use App\Services\Kills\Pilots;
use Inertia\Testing\AssertableInertia as Page;

/*
| Protecting a streamer on the admin pages. What a protection does is in HeldKillsTest.
*/
beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo('2026-03-01 12:00:00');
    $this->admin = User::factory()->admin()->create(['name' => 'Full Admin']);
    $this->vex = User::factory()->create(['name' => 'Vex']);
    $this->address = "/admin/accounts/{$this->vex->id}";
    signedInAs($this->admin);
});

function signedInAs(User $user): void
{
    test()->actingAs($user)->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
}

it('protects somebody for as long as was chosen, changes it, and ends it', function (): void {
    $this->from($this->address)->post("{$this->address}/protection", ['delay' => '30m', 'length' => '30d'])
        ->assertRedirect($this->address)->assertSessionHas('notice', 'Vex is protected. The pages of the killboard follow within a few minutes.')->assertSessionMissing('problem');
    $this->get($this->address)->assertInertia(fn (Page $page) => $page
        ->where('protection', ['until' => '2026-03-31T12:00:00.000000Z', 'delay' => '30m'])
        ->where('delays', ['15m', '30m', '1h', '2h', '3h', '6h', '12h', '24h'])
        ->where('protectionLengths', ['1d', '3d', '7d', '14d', '30d', '90d', '180d', '365d'])
        ->where('log.0.text', 'Kills and losses held back (delay: 30 minutes, for: 30 days)'));

    $this->post("{$this->address}/protection", ['delay' => '6h', 'length' => '1d'])->assertSessionHas('notice');
    expect(Protection::query()->sole())->delay->toBe(HoldDelay::SixHours)->ends_at->toDateTimeString()->toBe('2026-03-02 12:00:00');

    $this->delete("{$this->address}/protection")->assertRedirect()->assertSessionHas('notice', 'Vex is no longer protected. The pages of the killboard follow within a few minutes.');
    $this->get($this->address)->assertInertia(fn (Page $page) => $page->where('protection', null)->where('log.0.text', 'Protection ended'));
    // A second press, in another window, does no harm and is nothing for the log.
    $this->delete("{$this->address}/protection")->assertRedirect();

    expect(Protection::query()->count())->toBe(0)->and(AuditEntry::query()->oldest('id')->get()->map(fn (AuditEntry $entry): array => [$entry->action, $entry->account_id, $entry->actor_id, $entry->details])->all())->toBe([
        [AuditAction::AccountProtected, $this->vex->id, $this->admin->id, ['delay' => '30m', 'length' => '30d']],
        [AuditAction::AccountProtected, $this->vex->id, $this->admin->id, ['delay' => '6h', 'length' => '1d']],
        [AuditAction::AccountUnprotected, $this->vex->id, $this->admin->id, null],
    ]);
});

it('protects nobody while something is not chosen', function (array $input): void {
    $this->post("{$this->address}/protection", $input)->assertRedirect()
        ->assertSessionHas('problem', 'Choose how much later the kills appear, and for how long.')->assertSessionMissing('notice');

    expect(Protection::query()->count())->toBe(0)->and(AuditEntry::query()->count())->toBe(0);
})->with([
    'nothing' => [[]],
    'no length' => [['delay' => '30m']],
    'no delay' => [['length' => '30d']],
    'a made-up delay' => [['delay' => '5m', 'length' => '30d']],
    'forever' => [['delay' => '30m', 'length' => 'forever']],
    'lists' => [['delay' => ['30m'], 'length' => ['30d']]],
]);

it('is for full admins only', function (?AdminRole $role): void {
    Protection::factory()->for($this->vex)->create();
    signedInAs(User::factory()->create()->forceFill(['admin_role' => $role]));
    auth()->user()->save();

    $this->post("{$this->address}/protection", ['delay' => '1h', 'length' => '1d'])->assertNotFound();
    $this->delete("{$this->address}/protection")->assertNotFound();

    expect(Protection::query()->sole()->delay)->toBe(HoldDelay::HalfHour);
})->with(['a sub-admin' => [AdminRole::Sub], 'a player' => [null]]);

it('does not tell a sub-admin who is protected', function (): void {
    $this->post("{$this->address}/protection", ['delay' => '1h', 'length' => '1d']);
    signedInAs(User::factory()->admin(AdminRole::Sub)->create());

    $this->get($this->address)->assertOk()->assertInertia(fn (Page $page) => $page->where('protection', null)->where('log', []));
    $this->get('/admin?show=protected')->assertOk()->assertInertia(fn (Page $page) => $page->where('show', 'all')->has('accounts', 3)->where('accounts.2.protection', null));
});

it('knows no account that is gone', function (): void {
    foreach (['/admin/accounts/999999', '/admin/accounts/nobody'] as $address) {
        $this->post("{$address}/protection", ['delay' => '1h', 'length' => '1d'])->assertNotFound();
        $this->delete("{$address}/protection")->assertNotFound();
    }

    $this->vex->forceFill(['closed_at' => now(), 'banned_at' => now()])->save();
    $this->post("{$this->address}/protection", ['delay' => '1h', 'length' => '1d'])->assertNotFound();
});

it('lists who is protected, and no longer when it is over', function (): void {
    foreach (['A week' => 7, 'Over' => -1] as $name => $days) {
        Protection::factory()->for(User::factory()->create(['name' => $name]))->create(['ends_at' => now()->addDays($days)]);
    }

    $this->get('/admin?show=protected')->assertInertia(fn (Page $page) => $page
        ->where('show', 'protected')->has('accounts', 1)->where('accounts.0.name', 'A week')
        ->where('accounts.0.protection', ['until' => now()->addWeek()->toJSON(), 'delay' => '30m']));
    $this->get('/admin?q=Over')->assertInertia(fn (Page $page) => $page->where('accounts.0.protection', null));
});

it('says what is not held back yet, because the site does not know it', function (): void {
    $this->get($this->address)->assertInertia(fn (Page $page) => $page->where('pilots', [])->where('withoutNumber', []));

    $known = Player::factory()->for($this->vex)->create(['name' => 'Sample_Vex']);
    Player::factory()->for($this->vex)->create(['name' => 'Second_Vex']);
    app(Pilots::class)->learn(Kill::LIVE, '101', $known, confirmed: true);

    $this->get($this->address)->assertInertia(fn (Page $page) => $page->where('withoutNumber', ['Second_Vex']));
});

it('says on the page of a kill until when it is held', function (): void {
    $kill = Kill::factory()->create(['killer_id' => Player::factory()->for($this->vex)->create()->id, 'destroyed_at' => now()->subMinutes(10)]);
    $page = fn () => $this->get("/admin/kills/{$kill->id}")->assertOk();
    $page()->assertInertia(fn (Page $page) => $page->where('heldUntil', null)->where('hasPage', true));

    $protection = Protection::factory()->for($this->vex)->create();
    $page()->assertInertia(fn (Page $page) => $page->where('heldUntil', now()->addMinutes(20)->toJSON())->where('hasPage', false)->where('isHidden', false));

    // The end of the protection comes first.
    $protection->update(['ends_at' => now()->addMinutes(5)]);
    $page()->assertInertia(fn (Page $page) => $page->where('heldUntil', now()->addMinutes(5)->toJSON()));

    $this->travel(5)->minutes();
    $page()->assertInertia(fn (Page $page) => $page->where('heldUntil', null)->where('hasPage', true)->where('isHidden', false));
});
