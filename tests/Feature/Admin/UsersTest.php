<?php

use App\Enums\AdminRole;
use App\Enums\AgreedIn;
use App\Enums\AuditAction;
use App\Enums\BanLength;
use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Http\Middleware\OnlyAdmins;
use App\Models\AuditEntry;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\Player;
use App\Models\TermsAgreement;
use App\Models\User;
use App\Services\AccountRemoval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;

beforeEach(function (): void {
    $this->withoutVite();
    $this->freezeSecond();
    $this->admin = User::factory()->admin()->create(['name' => 'Full Admin']);
    $this->sub = User::factory()->admin(AdminRole::Sub)->create(['name' => 'Sub Admin']);
    $this->actingAs($this->admin)->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
});

/**
 * Who is in a list of the page with the users, in the order of the page.
 *
 * @return list<string|null>
 */
function namesOnPage(string $address): array
{
    return array_column(test()->get($address)->assertOk()->inertiaProps('accounts'), 'name');
}

function reportedKill(?User $user, array $kill = [], ?string $former = null): Kill
{
    $kill = Kill::factory()->create(['reports_count' => 1, 'standing' => KillStanding::Unconfirmed, ...$kill]);
    (new KillReport)->forceFill([
        'kill_id' => $kill->id, 'user_id' => $user?->id, 'former_account' => $former, 'role' => ReporterRole::Killer, 'killer_id' => $kill->killer_id,
        'victim_game_id' => $kill->victim_game_id, 'key' => hash('sha256', (string) $kill->id), 'payload' => ['reason' => 'Combat', 'vehicle_class' => $kill->ship->class_name],
    ])->save();

    return $kill;
}

it('lists everybody, the newest first, with what an admin looks for', function (): void {
    $vex = User::factory()->create(['name' => 'Vex', 'avatar' => 'https://cdn.discordapp.com/avatars/1/a.webp']);
    Player::factory()->for($vex)->create(['name' => 'Test-Maru']);
    Player::factory()->for($vex)->verified()->create(['name' => 'Sample_Vex']);
    $vex->forceFill(['banned_at' => now(), 'banned_until' => now()->addDay()])->save();

    $this->get('/admin')->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('admin/Accounts', false)
        ->where('show', 'all')->where('search', null)->where('older', null)
        ->has('accounts', 3)
        ->where('accounts.0', [
            'key' => (string) $vex->id, 'number' => $vex->id, 'name' => 'Vex', 'avatar' => 'https://cdn.discordapp.com/avatars/1/a.webp',
            'ban' => ['since' => now()->toJSON(), 'until' => now()->addDay()->toJSON()], 'protection' => null, 'role' => null,
            'pilots' => [
                ['name' => 'Sample_Vex', 'url' => '/players/Sample_Vex', 'verified' => true],
                ['name' => 'Test-Maru', 'url' => '/players/Test-Maru', 'verified' => false],
            ],
            'since' => $vex->created_at->toJSON(),
        ])
        ->where('accounts.1.role', 'sub')->where('accounts.2.role', 'full'));
});

it('finds people by their name in Discord, a pilot or the number', function (): void {
    $vex = User::factory()->create(['name' => 'Sample Vex']);
    Player::factory()->for($vex)->create(['name' => 'Night_Owl']);
    $maru = User::factory()->create(['name' => 'Maru']);
    Player::factory()->for($maru)->create(['name' => 'Test-Maru']);
    Player::factory()->create(['name' => 'Nobodys_Owl']);

    expect(namesOnPage('/admin?q=sample+v'))->toBe(['Sample Vex'])
        ->and(namesOnPage('/admin?q=night_o'))->toBe(['Sample Vex'])
        ->and(namesOnPage('/admin?q=OWL'))->toBe(['Sample Vex'])
        ->and(namesOnPage('/admin?q=maru'))->toBe(['Maru'])
        ->and(namesOnPage("/admin?q={$maru->id}"))->toBe(['Maru'])
        ->and(namesOnPage('/admin?q=%20Maru%20'))->toBe(['Maru'])
        ->and(namesOnPage('/admin?q=999999999999999999'))->toBe([])
        ->and(namesOnPage('/admin?q=Nobodys_Owl'))->toBe([])
        // No text at all: everybody.
        ->and(namesOnPage('/admin?q=%20'))->toHaveCount(4)
        ->and(namesOnPage('/admin?q[]=Maru&show[]=banned'))->toHaveCount(4);
});

it('takes every character of a search as it is', function (string $search, string $name): void {
    foreach (['100% Vex', 'under_score', 'wow!', 'x'] as $other) {
        User::factory()->create(['name' => $other]);
    }

    expect(namesOnPage('/admin?q='.urlencode($search)))->toBe([$name]);
})->with([
    'a percent sign' => ['%', '100% Vex'],
    'an underscore' => ['_', 'under_score'],
    'an exclamation mark' => ['!', 'wow!'],
    'all in one' => ['0% V', '100% Vex'],
]);

it('takes the characters of a pilot as they are, too', function (): void {
    Player::factory()->for(User::factory()->create(['name' => 'One']))->create(['name' => 'Night_Owl']);
    Player::factory()->for(User::factory()->create(['name' => 'Two']))->create(['name' => 'Night-Owl']);

    expect(namesOnPage('/admin?q=night_owl'))->toBe(['One']);
});

it('lists who is banned, and no longer when the ban is over', function (): void {
    foreach (['Forever' => null, 'A week' => now()->addWeek(), 'Over' => now()->subMinute(), 'Never' => false] as $name => $until) {
        User::factory()->create(['name' => $name])
            ->forceFill($until === false ? [] : ['banned_at' => now()->subDays(8), 'banned_until' => $until])->save();
    }

    expect(namesOnPage('/admin?show=banned'))->toBe(['A week', 'Forever'])
        ->and(namesOnPage('/admin?show=banned&q=week'))->toBe(['A week'])
        ->and(namesOnPage('/admin?show=banned&q=over'))->toBe([])
        ->and($this->get('/admin?q=Over')->inertiaProps('accounts.0.ban'))->toBeNull();

    $this->travel(7)->days();
    $this->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);

    expect(namesOnPage('/admin?show=banned'))->toBe(['Forever']);
});

it('says of an account whose ban is over nowhere that it is banned', function (): void {
    $user = User::factory()->create();
    $user->forceFill(['banned_at' => now()->subDays(2), 'banned_until' => now()])->save();
    $kill = reportedKill($user, ['suspicion' => KillStanding::TooMany]);

    $this->get("/admin/accounts/{$user->id}")->assertInertia(fn (Page $page) => $page->where('account.ban', null));
    $this->get("/admin/kills/{$kill->id}")->assertInertia(fn (Page $page) => $page->where('reports.0.isBanned', false));
    $this->get('/admin?show=suspicious')->assertInertia(fn (Page $page) => $page->where('suspicious.0.number', $user->id)->where('suspicious.0.isBanned', false));
});

it('lists who helps to run the site', function (): void {
    User::factory()->create();

    expect(namesOnPage('/admin?show=admins'))->toBe(['Sub Admin', 'Full Admin'])
        ->and(namesOnPage('/admin?show=admins&q=sub'))->toBe(['Sub Admin']);
});

it('goes on with older ones on the next page, in the same list and the same search', function (string $search): void {
    $users = User::factory()->count(51)->sequence(fn ($sequence): array => ['name' => "Zero 0 {$sequence->index}"])->create();
    $users->each(fn (User $user) => $user->forceFill(['banned_at' => now()])->save());
    User::factory()->create(['name' => "Zero 0 and {$search}, not banned"]);

    $first = $this->get('/admin?show=banned&q='.$search)->assertInertia(fn (Page $page) => $page->has('accounts', 50)->where('accounts.0.name', 'Zero 0 50'));
    $older = $first->inertiaProps('older');

    expect($older)->toBe("/admin?show=banned&q={$search}&before={$users[1]->id}")
        ->and(namesOnPage($older))->toBe(['Zero 0 0'])
        ->and($this->get($older)->inertiaProps('older'))->toBeNull();
})->with(['zero', '0']);

it('has a next page only when somebody is on it', function (): void {
    $oldest = User::factory()->count(48)->create()->first();
    $this->get('/admin')->assertInertia(fn (Page $page) => $page->has('accounts', 50)->where('older', null));

    User::factory()->create();

    $this->get('/admin')->assertInertia(fn (Page $page) => $page->has('accounts', 50)->where('older', "/admin?before={$this->sub->id}"));
    expect($oldest->id)->toBeGreaterThan($this->sub->id)->and(namesOnPage("/admin?before={$this->sub->id}"))->toBe(['Full Admin']);
});

it('lists who is answerable for suspicious kills, with the reasons in words', function (): void {
    $user = User::factory()->create(['name' => 'Forger']);
    $pilot = Player::factory()->for($user)->create(['name' => 'Forger_One']);
    $second = Player::factory()->for(User::factory())->create(['name' => 'Second_Account']);
    $former = (string) Str::uuid();
    reportedKill($user, ['killer_id' => $pilot->id, 'victim_id' => $second->id, 'suspicion' => KillStanding::SameVictim]);
    reportedKill($user, ['killer_id' => $pilot->id, 'victim_id' => $second->id, 'suspicion' => KillStanding::TooMany]);
    reportedKill($user, ['killer_id' => $pilot->id]);
    reportedKill(null, ['victim_id' => null, 'victim_game_id' => '100000000099', 'standing' => KillStanding::TooMany], $former);

    $this->get('/admin?show=suspicious&q=nobody')->assertOk()->assertInertia(fn (Page $page) => $page
        ->where('search', null)->where('accounts', [])
        ->where('suspicious', [
            [
                'key' => (string) $user->id, 'number' => $user->id, 'name' => 'Forger', 'isBanned' => false, 'pilots' => 'Forger_One', 'suspicious' => 2, 'kills' => 3,
                'why' => ['Too many: 1', 'Same victim: 1', "Mostly against Second_Account (account {$second->user_id}): 2"],
            ],
            [
                'key' => $former, 'number' => null, 'name' => null, 'isBanned' => false, 'pilots' => '', 'suspicious' => 1, 'kills' => 1,
                'why' => ['Too many: 1', 'Mostly against number 100000000099: 1'],
            ],
        ]));
});

it('shows an account with everything an admin decides by', function (): void {
    $user = User::factory()->create(['name' => 'Forger']);
    $pilot = Player::factory()->for($user)->create(['name' => 'Forger_One']);
    $token = $user->createToken('Test-PC', ['report-kills'])->accessToken;
    $suspicious = reportedKill($user, ['killer_id' => $pilot->id, 'suspicion' => KillStanding::SameVictim, 'destroyed_at' => now()->subHours(2)]);
    $counted = reportedKill($user, ['killer_id' => $pilot->id, 'standing' => KillStanding::Counted, 'reports_count' => 2, 'destroyed_at' => now()->subHour()]);
    $offBoard = reportedKill($user, ['killer_id' => $pilot->id, 'standing' => KillStanding::AtControls, 'destroyed_at' => now()->subHours(3)]);

    $this->get("/admin/accounts/{$user->id}")->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('admin/Account', false)
        ->where('account', [
            'key' => (string) $user->id, 'number' => $user->id, 'name' => 'Forger', 'avatar' => null, 'discordUrl' => "https://discord.com/users/{$user->discord_id}",
            'since' => $user->created_at->toJSON(), 'ban' => null, 'isClosed' => false, 'role' => null,
        ])
        ->where('pilots', [['name' => 'Forger_One', 'url' => '/players/Forger_One', 'verified' => false]])
        ->where('apps', [['id' => $token->id, 'name' => 'Test-PC', 'connectedAt' => $token->created_at->toJSON(), 'lastUsedAt' => null]])
        ->where('reports', 3)->where('alone', 2)->where('suspiciousCount', 1)
        ->where('lengths', ['1d', '3d', '7d', '14d', '30d', '90d', '180d', '365d', 'forever'])
        ->has('suspicious', 1)->where('suspicious.0.kill.id', $suspicious->id)->where('suspicious.0.why', 'Same victim')
        ->where('newest', fn ($newest): bool => collect($newest)->map(fn (array $row): array => [$row['kill']['id'], $row['why']])->all()
            === [[$counted->id, null], [$suspicious->id, 'Same victim'], [$offBoard->id, 'Not on the board']])
        ->where('log', []));
});

it('knows an account that was deleted by what its reports have in common', function (): void {
    $user = User::factory()->create();
    $kill = reportedKill($user, ['suspicion' => KillStanding::TooMany]);
    app(AccountRemoval::class)->remove($user);
    $former = KillReport::query()->sole()->former_account;

    $this->get("/admin/kills/{$kill->id}")->assertInertia(fn (Page $page) => $page
        ->component('admin/Kill', false)
        ->where('kill.id', $kill->id)->where('why', 'Too many')
        ->where('reports.0.account', $former)->where('reports.0.name', null)->where('reports.0.isBanned', false)->where('reports.0.from', 'the killer’s own app'));
    $this->get("/admin/accounts/{$former}")->assertOk()->assertInertia(fn (Page $page) => $page
        ->where('account.key', $former)->where('account.number', null)->where('account.name', null)->where('account.discordUrl', null)
        ->where('reports', 1)->where('suspiciousCount', 1)->where('pilots', [])->where('log', []));
    $this->get('/admin/accounts/'.strtoupper($former))->assertOk();

    // There is nobody to ban.
    $this->post("/admin/accounts/{$former}/ban", ['length' => '1d'])->assertNotFound();
    $this->delete("/admin/accounts/{$former}/ban")->assertNotFound();
});

it('does not find what is no account', function (string $account): void {
    $this->get("/admin/accounts/{$account}")->assertNotFound();
    $this->post("/admin/accounts/{$account}/ban", ['length' => '1d'])->assertNotFound();
    $this->delete("/admin/accounts/{$account}/reports")->assertNotFound();
    $this->delete("/admin/accounts/{$account}/suspicious-kills")->assertNotFound();
})->with([
    'nobody' => '999999', 'zero' => '0', 'a zero in front' => '01', 'too long a number' => str_repeat('9', 19), 'a name' => 'Vex',
    'a number that no report has' => '3f0c1b52-7f58-4a77-9f8e-0a1b2c3d4e5f',
]);

it('bans somebody for as long as was chosen', function (string $length, ?int $days): void {
    $user = User::factory()->create(['name' => 'Forger']);
    $this->travelTo('2026-03-01 12:00:00');
    $this->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);

    $this->from("/admin/accounts/{$user->id}")->post("/admin/accounts/{$user->id}/ban", ['length' => $length])
        ->assertRedirect("/admin/accounts/{$user->id}")
        ->assertSessionHas('notice', 'Forger is banned. The pages of the killboard follow within a few minutes.')->assertSessionMissing('problem');

    expect($user->fresh())->isBanned()->toBeTrue()
        ->banned_at->toDateTimeString()->toBe('2026-03-01 12:00:00')
        ->and($user->fresh()->banned_until?->toDateTimeString())->toBe($days === null ? null : now()->addDays($days)->toDateTimeString())
        ->and(AuditEntry::query()->sole())->action->toBe(AuditAction::AccountBanned)->account_id->toBe($user->id)->actor_id->toBe($this->admin->id)->details->toBe(['length' => $length]);
    $this->get('/admin/log')->assertInertia(fn (Page $page) => $page->where('entries.0.by', 'Full Admin'));
})->with([
    ['1d', 1],
    ['3d', 3],
    ['7d', 7],
    ['14d', 14],
    ['30d', 30],
    ['90d', 90],
    ['180d', 180],
    ['365d', 365],
    ['forever', null],
]);

it('has every length there is in the test above', function (): void {
    expect(array_column(BanLength::cases(), 'value'))->toBe(['1d', '3d', '7d', '14d', '30d', '90d', '180d', '365d', 'forever']);
});

it('bans nobody while no length is chosen', function (array $input): void {
    $user = User::factory()->create();
    $kill = reportedKill($user);

    $this->post("/admin/accounts/{$user->id}/ban", $input)->assertRedirect()->assertSessionHas('problem', 'Choose how long the ban lasts.')->assertSessionMissing('notice');

    expect($user->fresh()->banned_at)->toBeNull()->and($kill->fresh())->not->toBeNull()->and(AuditEntry::query()->count())->toBe(0);
})->with([
    'none' => [[]],
    'an empty one' => [['length' => '']],
    'a made-up one' => [['length' => '2d']],
    'a number of days' => [['length' => 7]],
    'a list' => [['length' => ['1d']]],
    'none, with everything to be removed' => [['remove' => true]],
]);

it('says in the language of the page that an account was deleted', function (): void {
    $user = User::factory()->create(['name' => 'Forger']);
    reportedKill($user, ['suspicion' => KillStanding::TooMany]);
    $this->post("/admin/accounts/{$user->id}/ban", ['length' => 'forever']);
    app(AccountRemoval::class)->remove($user->fresh());
    trans()->addLines(['admin.deleted_account' => 'Xdeleted'], 'en');

    $this->get("/admin/accounts/{$user->id}")->assertInertia(fn (Page $page) => $page->where('account.name', 'Xdeleted')->where('account.isClosed', true));
    $this->get('/admin?show=banned')->assertInertia(fn (Page $page) => $page->where('accounts.0.name', 'Xdeleted'));
    // The list and the log have words of their own for an account without a name.
    $this->get('/admin?show=suspicious')->assertInertia(fn (Page $page) => $page->where('suspicious.0.name', null));
    $this->get('/admin/log')->assertInertia(fn (Page $page) => $page->where('entries.0.accountName', null));
});

it('changes how long a ban lasts, and takes it back', function (): void {
    $user = User::factory()->create(['name' => 'Forger']);
    $user->forceFill(['banned_at' => now()->subDays(5), 'banned_until' => null])->save();

    $this->post("/admin/accounts/{$user->id}/ban", ['length' => '1d'])->assertSessionHas('notice', 'Forger is banned. The pages of the killboard follow within a few minutes.');
    expect($user->fresh())->banned_at->toEqual(now()->subDays(5))->banned_until->toEqual(now()->addDay());

    $this->delete("/admin/accounts/{$user->id}/ban")->assertRedirect()->assertSessionHas('notice', 'Forger is no longer banned. The pages of the killboard follow within a few minutes.');
    expect($user->fresh())->banned_at->toBeNull()->banned_until->toBeNull();

    // The second press of the button does nothing, and the log says nothing of it.
    $this->delete("/admin/accounts/{$user->id}/ban")->assertSessionHas('notice', 'Forger is no longer banned. The pages of the killboard follow within a few minutes.');
    expect(AuditEntry::query()->orderBy('id')->pluck('action')->all())->toBe([AuditAction::AccountBanned, AuditAction::AccountUnbanned]);
});

it('takes back everything somebody has reported along with the ban, when that was asked for', function (bool $remove): void {
    $user = User::factory()->create(['name' => 'Forger']);
    $alone = reportedKill($user);
    $other = reportedKill(User::factory()->create());

    $this->post("/admin/accounts/{$user->id}/ban", ['length' => 'forever', ...($remove ? ['remove' => true] : [])])
        ->assertSessionHas('notice', $remove
            ? 'Forger is banned. 1 report taken back. 1 kill gone from the board.'
            : 'Forger is banned. The pages of the killboard follow within a few minutes.');

    expect($user->fresh()->isBanned())->toBeTrue()
        ->and(Kill::query()->orderBy('id')->pluck('id')->all())->toBe($remove ? [$other->id] : [$alone->id, $other->id])
        ->and(AuditEntry::query()->orderBy('id')->pluck('action')->all())
        ->toBe([AuditAction::AccountBanned, ...($remove ? [AuditAction::ReportsRemoved] : [])]);
})->with(['with the reports' => [true], 'without them' => [false]]);

it('lets a sub-admin ban and unban, and remove nothing', function (): void {
    $user = User::factory()->create(['name' => 'Forger']);
    $kill = reportedKill($user, ['suspicion' => KillStanding::TooMany]);
    $this->actingAs($this->sub);

    foreach ([true, '1', 'on'] as $yes) {
        $this->post("/admin/accounts/{$user->id}/ban", ['length' => '1d', 'remove' => $yes])->assertNotFound();
    }

    $this->delete("/admin/accounts/{$user->id}/reports")->assertNotFound();
    $this->delete("/admin/accounts/{$user->id}/suspicious-kills")->assertNotFound();
    $this->delete("/admin/kills/{$kill->id}")->assertNotFound();
    expect($user->fresh()->banned_at)->toBeNull()->and($kill->fresh())->not->toBeNull()->and($kill->reports()->count())->toBe(1);

    $this->get("/admin/accounts/{$user->id}")->assertInertia(fn (Page $page) => $page->where('isFull', false));
    $this->post("/admin/accounts/{$user->id}/ban", ['length' => '1d', 'remove' => false])->assertSessionHas('notice');
    expect($user->fresh()->isBanned())->toBeTrue()->and($kill->fresh())->not->toBeNull();

    $this->delete("/admin/accounts/{$user->id}/ban")->assertSessionHas('notice');
    expect($user->fresh()->isBanned())->toBeFalse()
        ->and(AuditEntry::query()->pluck('actor_id')->unique()->all())->toBe([$this->sub->id]);
});

it('bans nobody who helps to run the site', function (string $who, string $target): void {
    $user = $this->{$target};
    $kill = reportedKill($user);
    $this->actingAs($this->{$who});

    $this->post("/admin/accounts/{$user->id}/ban", ['length' => 'forever'])
        ->assertSessionHas('problem', "{$user->name} helps to run this site and cannot be banned. An admin has to take that away first.");

    if ($who === 'admin') {
        $this->post("/admin/accounts/{$user->id}/ban", ['length' => 'forever', 'remove' => true])->assertSessionHas('problem');
    }

    expect($user->fresh())->banned_at->toBeNull()->admin_role->toBe($user->admin_role)
        ->and($kill->fresh())->not->toBeNull()
        ->and(AuditEntry::query()->count())->toBe(0);
})->with([
    'an admin, an admin' => ['admin', 'admin'],
    'an admin, a sub-admin' => ['admin', 'sub'],
    'a sub-admin, an admin' => ['sub', 'admin'],
    'a sub-admin, themselves' => ['sub', 'sub'],
]);

it('tells a full admin which of the site\'s channels are missing, and a sub-admin nothing of it', function (): void {
    $this->get('/admin')->assertInertia(fn (Page $page) => $page->where('missingChannels', ['feedback', 'log']));
    $this->actingAs($this->sub)->get('/admin')->assertInertia(fn (Page $page) => $page->where('missingChannels', []));
});

it('asks the database the same few things for a page full of users', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/admin')->assertOk();

        return count(DB::getQueryLog());
    };
    $few = $count();
    Player::factory()->count(30)->for(User::factory())->create();
    User::factory()->count(20)->has(Player::factory()->count(2))->create();

    expect($count())->toBe($few);
});

it('shows which terms of use somebody agreed to, where and when', function (): void {
    $vex = User::factory()->create();
    TermsAgreement::factory()->for($vex)->create(['version' => '2026-01-01', 'given_in' => AgreedIn::Site]);
    TermsAgreement::factory()->for($vex)->create(['version' => '2026-12-23', 'given_in' => AgreedIn::App, 'app_version' => '0.7.0']);
    TermsAgreement::factory()->for(User::factory())->create();

    $this->get("/admin/accounts/{$vex->id}")->assertInertia(fn (Page $page) => $page->where('hasAgreed', true)
        ->has('agreements', 2)
        ->where('agreements.0.version', '2026-12-23')->where('agreements.0.app', '0.7.0')
        ->where('agreements.1.version', '2026-01-01')->where('agreements.1.app', null));

    $this->get('/admin/accounts/'.User::factory()->hasNotAgreed()->create()->id)
        ->assertInertia(fn (Page $page) => $page->where('hasAgreed', false)->where('agreements', []));
});
