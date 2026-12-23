<?php

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Enums\ChannelPurpose;
use App\Http\Middleware\OnlyAdmins;
use App\Models\AppLink;
use App\Models\AuditEntry;
use App\Models\DiscordChannel;
use App\Models\Feedback;
use App\Models\Kill;
use App\Models\Player;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Audit\AuditText;
use App\Services\Terms;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as DiscordUser;

beforeEach(function (): void {
    Queue::fake();
    $this->withoutVite();
    config()->set('services.discord.client_id', 'test-client');
    config()->set('services.discord.client_secret', 'test-secret');
});

function signsInWithDiscord(string $discordId, string $name): void
{
    Socialite::fake('discord', (new DiscordUser)->setRaw(['id' => $discordId, 'username' => $name])->map(['id' => $discordId, 'name' => $name]));
    $answer = test()->get('/sign-in/discord/callback?code=x')->assertRedirect();

    if ($answer->headers->get('Location') === route('agree')) {
        test()->post('/agree', ['version' => Terms::version()])->assertRedirect();
    }
}

/**
 * The log as it is stored, without the times.
 *
 * @return list<array{string, int|null, int|null, array<string, int|string>|null}> what, by whom, to whom, and the details
 */
function logAsStored(): array
{
    return AuditEntry::query()->orderBy('id')->get()
        ->map(fn (AuditEntry $entry): array => [$entry->action->value, $entry->actor_id, $entry->account_id, $entry->details])->all();
}

/**
 * The log in words, the oldest first.
 *
 * @return list<array{string, string|null}> what happened, and who did it
 */
function logInWords(): array
{
    return array_map(fn (array $line): array => [$line['text'], $line['by']], AuditText::lines(AuditEntry::query()->orderBy('id')->get()));
}

it('keeps what happens to an account while its owner uses it, in numbers', function (): void {
    signsInWithDiscord('200000000000000001', 'Sample Vex');
    $user = User::query()->sole();

    // A PC is connected by its app, with nobody signed in.
    $this->flushSession();
    Auth::forgetGuards();
    $code = $this->postJson('/api/app/v1/links', ['device_name' => 'Secret-PC', 'app_version' => '1.0.0', 'public_key' => base64_encode(random_bytes(32))])->assertCreated()->json('device_code');
    AppLink::query()->sole()->update(['user_id' => $user->id, 'approved_at' => now()]);
    $this->postJson('/api/app/v1/links/token', ['device_code' => $code])->assertOk();

    $user->forceFill(['rsi_code' => 'ABCDEFGHJK'])->save();
    Http::fake([
        'robertsspaceindustries.com/*' => Http::response(rsiProfilePage(name: 'Sample_Vex', bio: '[sc-killboard:ABCDEFGHJK]')),
        'discord.com/api/v10/oauth2/token' => Http::response(['webhook' => [
            'id' => '300000000000000001', 'token' => str_repeat('s', 68), 'guild_id' => '400000000000000001', 'channel_id' => '500000000000000001',
        ]]),
        'discord.com/api/v10/webhooks/300000000000000001/*' => Http::response(['id' => '1']),
    ]);
    $this->actingAs($user->fresh())->post('/verify', ['pilot' => 'Sample_Vex'])->assertSessionHas('status', 'verify.done');
    $this->post('/feedback', ['kind' => 'bug', 'text' => 'Secret words'])->assertSessionHasNoErrors()->assertRedirect(route('feedback'));
    $feedback = Feedback::query()->sole()->id;
    parse_str((string) parse_url((string) $this->get('/account/discord/choose')->headers->get('Location'), PHP_URL_QUERY), $asked);
    $this->get('/sign-in/discord/callback?code=x&state='.$asked['state'])->assertSessionHas('status', 'discord.added');
    $this->delete('/account/discord/'.$user->discordChannels()->sole()->id)->assertRedirect();
    $this->delete('/account/apps/'.$user->tokens()->sole()->id)->assertRedirect();
    $this->delete('/account')->assertRedirect(route('home'));

    expect(logAsStored())->toBe([
        ['account.created', $user->id, $user->id, null],
        ['app.connected', null, $user->id, null],
        ['pilot.verified', $user->id, $user->id, ['pilot' => Player::query()->sole()->id]],
        ['feedback.sent', $user->id, $user->id, ['feedback' => $feedback]],
        ['channel.added', $user->id, $user->id, ['purpose' => 'kills']],
        ['channel.removed', $user->id, $user->id, ['purpose' => 'kills']],
        ['app.disconnected', $user->id, $user->id, null],
        ['account.deleted', $user->id, $user->id, null],
    ])->and(json_encode(DB::table('audit_entries')->get()))->not->toContain('Vex')->not->toContain('Secret')
        // Nobody needs to be named who did it to their own account.
        ->and(logInWords())->toBe([
            ['New account', null],
            ['PC connected', null],
            ['Pilot verified', null],
            ["Feedback {$feedback} sent", null],
            ['Discord channel chosen for kills', null],
            ['Discord channel for kills taken back', null],
            ['PC disconnected', null],
            ['Account deleted by its owner', null],
        ]);
});

it('says when an app disconnects itself', function (): void {
    $user = User::factory()->create();

    $this->withToken($user->createToken('Test-PC', ['report-kills'])->plainTextToken)->deleteJson('/api/app/v1/session')->assertNoContent();

    expect(logAsStored())->toBe([['app.disconnected', $user->id, $user->id, null]]);
});

it('keeps the sign-ins of those who run the site, and of nobody else', function (): void {
    User::factory()->create(['discord_id' => '200000000000000001']);
    $admin = User::factory()->admin()->create(['discord_id' => '200000000000000002']);
    $sub = User::factory()->admin(AdminRole::Sub)->create(['discord_id' => '200000000000000003']);

    foreach (['200000000000000001', '200000000000000002', '200000000000000003'] as $discordId) {
        Auth::forgetGuards();
        signsInWithDiscord($discordId, 'Somebody');
    }

    expect(logAsStored())->toBe([['admin.signed_in', $admin->id, $admin->id, ['role' => 'full']], ['admin.signed_in', $sub->id, $sub->id, ['role' => 'sub']]])
        ->and(logInWords())->toBe([['Signed in as an admin', null], ['Signed in as a sub-admin', null]]);
});

it('says which admin did what, in words', function (): void {
    $admin = User::factory()->admin()->create(['name' => 'Full Admin']);
    $sub = User::factory()->admin(AdminRole::Sub)->create(['name' => 'Sub Admin']);
    $user = User::factory()->create(['name' => 'Forger']);
    $kill = Kill::factory()->create();
    $kill->reports()->create(['user_id' => $user->id, 'role' => 'witness', 'key' => str_repeat('a', 64), 'payload' => []]);
    $this->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);
    DiscordChannel::factory()->ofSite(ChannelPurpose::Log)->create();

    $this->actingAs($admin)->post("/admin/accounts/{$user->id}/sub-admin");
    $this->delete("/admin/accounts/{$user->id}/sub-admin");
    $this->delete("/admin/kills/{$kill->id}");
    $this->delete('/admin/discord/log');
    $this->actingAs($sub)->post("/admin/accounts/{$user->id}/ban", ['length' => '7d']);
    $this->delete("/admin/accounts/{$user->id}/ban");

    expect(logInWords())->toBe([
        ['Made a sub-admin', 'Full Admin'],
        ['No longer a sub-admin', 'Full Admin'],
        ["Kill {$kill->id} removed", 'Full Admin'],
        ['Discord channel for the log taken back', 'Full Admin'],
        ['Account banned (1 week)', 'Sub Admin'],
        ['Ban taken back', 'Sub Admin'],
    ]);

    // Whoever is gone has no name any more, in what they did and in what happened to them.
    $sub->delete();
    $user->delete();
    expect(logInWords()[4])->toBe(['Account banned (1 week)', "account {$sub->id}"]);
    $this->actingAs($admin)->get('/admin/log')->assertInertia(fn (Page $page) => $page->where('entries.0.account', $user->id)->where('entries.0.accountName', null));
});

it('says what was done with a command', function (): void {
    $user = User::factory()->create(['name' => 'Forger']);
    $pilot = Player::factory()->for($user)->create(['name' => 'Forger_One']);
    $kill = Kill::factory()->for($pilot, 'killer')->create();
    $report = $kill->reports()->create(['user_id' => $user->id, 'role' => 'killer', 'killer_id' => $pilot->id, 'key' => str_repeat('a', 64), 'payload' => []]);

    $this->artisan('accounts:ban', ['account' => $user->id, '--for' => '3d', '--force' => true])->assertSuccessful();
    $this->artisan('accounts:unban', ['account' => $user->id, '--force' => true])->assertSuccessful();
    $this->artisan('accounts:admin', ['account' => (string) $user->id, '--force' => true])->assertSuccessful();
    $this->artisan('accounts:admin', ['account' => (string) $user->id, '--remove' => true, '--force' => true])->assertSuccessful();
    $this->artisan('reports:remove', ['kill' => $kill->id, '--report' => $report->id, '--force' => true])->assertSuccessful();
    $this->artisan('pilots:release', ['name' => 'Forger_One'])->assertSuccessful();
    $this->artisan('pilots:remove', ['name' => 'Forger_One', '--force' => true])->assertSuccessful();

    expect(logInWords())->toBe([
        ['Account banned (3 days)', 'a command'],
        ['Ban taken back', 'a command'],
        ['Made an admin', 'a command'],
        ['No longer an admin', 'a command'],
        ['1 report removed. 1 kill gone from the board.', 'a command'],
        ['Pilot taken away from the account', 'a command'],
        ['Pilot taken off the board, as they asked', 'a command'],
    ])->and(json_encode(DB::table('audit_entries')->get()))->not->toContain('Forger');
});

it('has words for everything it can keep, also when the details are missing', function (AuditAction $action): void {
    app(AuditLog::class)->record($action);

    expect(logInWords()[0][0])->not->toBe('')->not->toContain('admin.')->not->toContain('{');
})->with(AuditAction::cases());

it('shows the newest first, and older ones on the next page', function (): void {
    $user = User::factory()->create(['name' => 'Vex']);
    AuditEntry::query()->insert(array_map(fn (int $number): array => [
        'action' => 'feedback.sent', 'account_id' => $user->id, 'details' => json_encode(['feedback' => $number]), 'created_at' => now(),
    ], range(1, 51)));
    $entries = AuditEntry::query()->orderBy('id')->get();
    $this->actingAs(User::factory()->admin()->create())->withSession([OnlyAdmins::SIGNED_IN_AT => now()->getTimestamp()]);

    $this->get('/admin/log')->assertOk()->assertInertia(fn (Page $page) => $page
        ->component('admin/Log', false)
        ->has('entries', 50)->where('older', "/admin/log?before={$entries[1]->id}")
        ->where('entries.0', [
            'id' => $entries[50]->id, 'at' => $entries[50]->created_at->toJSON(), 'text' => 'Feedback 51 sent', 'account' => $user->id, 'accountName' => 'Vex', 'by' => null, 'byAccount' => null,
        ]));
    $this->get("/admin/log?before={$entries[1]->id}")
        ->assertInertia(fn (Page $page) => $page->has('entries', 1)->where('entries.0.text', 'Feedback 1 sent')->where('older', null));

    // The page of the account has the newest of its own.
    AuditEntry::query()->create(['action' => AuditAction::AccountCreated, 'account_id' => User::factory()->create()->id]);
    $this->get("/admin/accounts/{$user->id}")->assertInertia(fn (Page $page) => $page->has('log', 20)->where('log.0.text', 'Feedback 51 sent'));
});

it('deletes entries after a year', function (): void {
    foreach (['old' => 366, 'young' => 364] as $name => $days) {
        (new AuditEntry)->forceFill(['action' => AuditAction::FeedbackSent, 'details' => ['feedback' => $name], 'created_at' => now()->subDays($days)])->save();
    }

    $event = collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event): bool => $event->description === 'delete old log entries');
    expect($event->expression)->toBe('5 4 * * *');
    $event->run(app());

    expect(AuditEntry::query()->pluck('details')->all())->toBe([['feedback' => 'young']]);
});
