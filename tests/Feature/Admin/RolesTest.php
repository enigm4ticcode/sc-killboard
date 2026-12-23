<?php

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Http\Middleware\OnlyAdmins;
use App\Models\AuditEntry;
use App\Models\Player;
use App\Models\User;
use App\Services\Terms;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as DiscordUser;

beforeEach(function (): void {
    $this->withoutVite();
    $this->admin = User::factory()->admin()->create(['name' => 'Full Admin']);
    $this->player = User::factory()->create(['name' => 'Vex']);
    $this->actingAs($this->admin)->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
});

it('makes somebody a sub-admin and takes that away again', function (): void {
    $account = "/admin/accounts/{$this->player->id}";

    $this->from($account)->post("{$account}/sub-admin")->assertRedirect($account)
        ->assertSessionHas('notice', 'Vex is a sub-admin now. Their account page has a link to the admin pages.');
    expect($this->player->fresh()->admin_role)->toBe(AdminRole::Sub);

    $this->from($account)->delete("{$account}/sub-admin")->assertRedirect($account)->assertSessionHas('notice', 'Vex is no longer a sub-admin.');
    expect($this->player->fresh()->admin_role)->toBeNull();

    expect(AuditEntry::query()->orderBy('id')->get(['action', 'actor_id', 'account_id', 'details'])->toArray())->toBe([
        ['action' => AuditAction::AdminAdded->value, 'actor_id' => $this->admin->id, 'account_id' => $this->player->id, 'details' => ['role' => 'sub']],
        ['action' => AuditAction::AdminRemoved->value, 'actor_id' => $this->admin->id, 'account_id' => $this->player->id, 'details' => ['role' => 'sub']],
    ]);
});

it('does nothing the second time a button is pressed', function (): void {
    foreach (['post', 'post', 'delete', 'delete'] as $press) {
        $this->{$press}("/admin/accounts/{$this->player->id}/sub-admin")->assertRedirect()->assertSessionHas('notice');
    }

    expect(AuditEntry::query()->count())->toBe(2);
});

it('makes nobody more than a sub-admin, whatever is sent along', function (): void {
    $this->post("/admin/accounts/{$this->player->id}/sub-admin", ['role' => 'full', 'admin_role' => 'full'])->assertRedirect();

    expect($this->player->fresh()->admin_role)->toBe(AdminRole::Sub);
});

it('makes no sub-admin of somebody who is banned', function (): void {
    $this->player->forceFill(['banned_at' => now(), 'banned_until' => now()->addDay()])->save();

    $this->post("/admin/accounts/{$this->player->id}/sub-admin")->assertRedirect()
        ->assertSessionHas('problem', 'Vex is banned. Take the ban back first.')->assertSessionMissing('notice');
    expect($this->player->fresh()->admin_role)->toBeNull()->and(AuditEntry::query()->count())->toBe(0);

    // Over by itself.
    $this->travel(25)->hours();
    $this->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()])->post("/admin/accounts/{$this->player->id}/sub-admin")->assertSessionHas('notice');
    expect($this->player->fresh()->admin_role)->toBe(AdminRole::Sub);
});

it('touches no full admin, not even the one who asks', function (string $who): void {
    $target = $who === 'themselves' ? $this->admin : User::factory()->admin()->create();

    $this->post("/admin/accounts/{$target->id}/sub-admin")->assertNotFound();
    $this->delete("/admin/accounts/{$target->id}/sub-admin")->assertNotFound();

    expect($target->fresh()->admin_role)->toBe(AdminRole::Full)->and(AuditEntry::query()->count())->toBe(0);
})->with(['themselves', 'another one']);

it('does not find an account that is none', function (string $account): void {
    $this->post("/admin/accounts/{$account}/sub-admin")->assertNotFound();
    $this->delete("/admin/accounts/{$account}/sub-admin")->assertNotFound();
})->with(['999999', '0', '01', 'Vex', '3f0c1b52-7f58-4a77-9f8e-0a1b2c3d4e5f', '9999999999999999999']);

it('lets neither players nor sub-admins change what anybody may do', function (?AdminRole $role): void {
    $this->player->forceFill(['admin_role' => $role])->save();
    $other = User::factory()->admin(AdminRole::Sub)->create();
    $friend = User::factory()->create();
    $this->actingAs($this->player);

    foreach ([$this->player, $friend, $other, $this->admin] as $target) {
        $this->post("/admin/accounts/{$target->id}/sub-admin", ['role' => 'full'])->assertNotFound();
        $this->delete("/admin/accounts/{$target->id}/sub-admin")->assertNotFound();
    }

    expect($this->player->fresh()->admin_role)->toBe($role)
        ->and($friend->fresh()->admin_role)->toBeNull()
        ->and($other->fresh()->admin_role)->toBe(AdminRole::Sub)
        ->and($this->admin->fresh()->admin_role)->toBe(AdminRole::Full);
})->with(['a player' => [null], 'a sub-admin' => [AdminRole::Sub]]);

it('keeps what somebody may do through a sign-in, and gives a new account nothing', function (string $discordId, ?AdminRole $role): void {
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
    User::factory()->admin(AdminRole::Sub)->create(['discord_id' => '200000000000000001']);
    $raw = ['id' => $discordId, 'username' => 'vex', 'admin_role' => 'full'];
    Socialite::fake('discord', (new DiscordUser)->setRaw($raw)->map(['id' => $discordId, 'name' => 'vex', 'admin_role' => 'full']));

    $this->get('/sign-in/discord/callback?code=x')->assertRedirect();
    if ($role === null) {
        $this->post('/agree', ['version' => Terms::version(), 'admin_role' => 'full'])->assertRedirect(route('app'));
    }

    expect(User::query()->where('discord_id', $discordId)->sole()->admin_role)->toBe($role);
})->with(['a sub-admin' => ['200000000000000001', AdminRole::Sub], 'somebody new' => ['200000000000000002', null]]);

it('makes a full admin with the command, by number or by pilot', function (string $by): void {
    Player::factory()->for($this->player)->create(['name' => 'Sample_Vex']);

    $this->artisan('accounts:admin', ['account' => $by === 'number' ? (string) $this->player->id : 'sample_vex'])
        ->expectsConfirmation("Let Vex (account {$this->player->id}) do everything on the admin pages: ban accounts, remove kills, choose sub-admins?", 'yes')
        ->expectsOutputToContain("Vex (account {$this->player->id}) is an admin now.")
        ->assertSuccessful();

    expect($this->player->fresh()->admin_role)->toBe(AdminRole::Full)
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::AdminAdded)->account_id->toBe($this->player->id)->details->toBe(['role' => 'full']);
})->with(['number', 'pilot']);

it('changes nothing without a yes', function (): void {
    $this->artisan('accounts:admin', ['account' => (string) $this->player->id])
        ->expectsConfirmation("Let Vex (account {$this->player->id}) do everything on the admin pages: ban accounts, remove kills, choose sub-admins?", 'no')
        ->assertFailed();
    $this->artisan('accounts:admin', ['account' => (string) $this->admin->id, '--remove' => true])
        ->expectsConfirmation("Take the admin pages away from Full Admin (account {$this->admin->id})?", 'no')
        ->assertFailed();

    expect($this->player->fresh()->admin_role)->toBeNull()
        ->and($this->admin->fresh()->admin_role)->toBe(AdminRole::Full)
        ->and(AuditEntry::query()->count())->toBe(0);
});

it('takes either role away with the command', function (AdminRole $role): void {
    $user = User::factory()->admin($role)->create();

    $this->artisan('accounts:admin', ['account' => (string) $user->id, '--remove' => true, '--force' => true])
        ->expectsOutputToContain("Account {$user->id} is no longer an admin.")->assertSuccessful();

    expect($user->fresh()->admin_role)->toBeNull()
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::AdminRemoved)->account_id->toBe($user->id)->details->toBe(['role' => $role->value]);
})->with(AdminRole::cases());

it('makes a sub-admin a full one with the command', function (): void {
    $sub = User::factory()->admin(AdminRole::Sub)->create();

    $this->artisan('accounts:admin', ['account' => (string) $sub->id, '--force' => true])->assertSuccessful();

    expect($sub->fresh()->admin_role)->toBe(AdminRole::Full);
});

it('has nothing to do for who is one already, or is none', function (): void {
    $this->artisan('accounts:admin', ['account' => (string) $this->admin->id])->expectsOutputToContain('is an admin already')->assertSuccessful();
    $this->artisan('accounts:admin', ['account' => (string) $this->player->id, '--remove' => true])->expectsOutputToContain('is not an admin')->assertSuccessful();

    expect(AuditEntry::query()->count())->toBe(0);
});

it('makes no admin of somebody who is banned, but takes it away from one', function (): void {
    $this->player->forceFill(['banned_at' => now()])->save();
    $this->artisan('accounts:admin', ['account' => (string) $this->player->id, '--force' => true])
        ->expectsOutputToContain("Account {$this->player->id} is banned.")->assertFailed();
    expect($this->player->fresh()->admin_role)->toBeNull();

    $this->player->forceFill(['admin_role' => AdminRole::Sub])->save();
    $this->artisan('accounts:admin', ['account' => (string) $this->player->id, '--remove' => true, '--force' => true])->assertSuccessful();
    expect($this->player->fresh()->admin_role)->toBeNull();
});

it('refuses an account it does not know', function (string $account): void {
    Player::factory()->create(['name' => 'Nobodys_Pilot']);

    $this->artisan('accounts:admin', ['account' => $account, '--force' => true])
        ->expectsOutputToContain('There is no account with this number or pilot.')->assertFailed();

    expect(User::query()->whereNotNull('admin_role')->pluck('id')->all())->toBe([$this->admin->id]);
})->with([
    'a number nobody has' => '999999', 'too long a number' => str_repeat('9', 30), 'a name in Discord' => 'Vex', 'a pilot without an account' => 'Nobodys_Pilot',
    'nothing' => '', 'a negative number' => '-1',
]);
