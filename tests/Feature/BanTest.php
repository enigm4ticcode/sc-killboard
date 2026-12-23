<?php

use App\Enums\AuditAction;
use App\Enums\BanLength;
use App\Models\AuditEntry;
use App\Models\Ban;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\User;
use App\Services\AccountRemoval;
use App\Services\Kills\Bans;
use App\Services\Kills\Moderation;
use App\Services\Kills\Pilots;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
| Vex is banned in most of these. Maru plays by the rules. "Second" is another account of the person behind Vex.
*/
beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    $this->freezeSecond();
    $this->vex = User::factory()->create(['name' => 'Vex']);
    $this->maru = User::factory()->create(['name' => 'Maru']);
    $this->second = User::factory()->create(['name' => 'Second']);
});

/**
 * What an app sends: this pilot says that Sample_Vex (101) destroyed a ship of Test-Maru (102).
 *
 * @param  array{string, string}  $pilot  name and game number
 */
function sendKill(User $user, array $pilot, string $vehicle, int $minutesAgo = 0, string $language = 'en', string $environment = 'LIVE'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('Test-PC', ['report-kills'])->plainTextToken)
        ->withHeader('Accept-Language', $language)
        ->postJson('/api/app/v1/kills', [
            'app_version' => '1.0.0',
            'environment' => $environment,
            'pilot' => ['name' => $pilot[0], 'game_id' => $pilot[1]],
            'kills' => [[
                'key' => hash('sha256', "{$pilot[0]} {$vehicle}"),
                'destroyed_at' => now()->subMinutes($minutesAgo)->format('Y-m-d\TH:i:s.v\Z'),
                'vehicle_id' => $vehicle,
                'vehicle_class' => 'RSI_Mantis',
                'owner_id' => '102',
                'killer' => ['name' => 'Sample_Vex', 'game_id' => '101'],
                'reason' => 'Combat',
            ]],
        ]);
}

function ban(User $user, BanLength $length = BanLength::Forever): void
{
    app(Moderation::class)->ban($user->fresh(), $length);
}

/**
 * Shows on the RSI profile that the pilot belongs to this account.
 */
function provesPilot(User $user, string $name): TestResponse
{
    $user->forceFill(['rsi_code' => 'ABCDEFGHJK'])->save();
    app()->forgetInstance(HttpFactory::class);
    Http::clearResolvedInstance(HttpFactory::class);
    Http::fake(['robertsspaceindustries.com/*' => Http::response(rsiProfilePage(name: $name, bio: '[sc-killboard:ABCDEFGHJK]'))]);

    return test()->actingAs($user->fresh(), 'web')->post('/verify', ['pilot' => $name]);
}

it('counts nothing a banned account reports, and tells the app until when', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1')->assertJsonPath('results.0.status', 'recorded')->assertJsonMissingPath('ban');
    ban($this->vex, BanLength::OneWeek);
    $until = now()->addWeek();

    sendKill($this->vex, ['Sample_Vex', '101'], '2')
        ->assertOk()
        // The app is done with this kill: it would count neither now nor later.
        ->assertJsonPath('results.0.status', 'ignored')
        ->assertJsonPath('results.0.message', 'Your account is banned until '.$until->isoFormat('LLL').' UTC, so this kill does not count.')
        ->assertJsonPath('ban', ['until' => $until->toJSON(), 'pilot' => null, 'url' => route('account')]);

    $this->getJson('/api/app/v1/session')->assertJsonPath('ban', ['until' => $until->toJSON(), 'url' => route('account')]);
    expect(Kill::query()->count())->toBe(1);
});

it('says that a ban without an end has none', function (): void {
    ban($this->vex);

    sendKill($this->vex, ['Sample_Vex', '101'], '1')
        ->assertJsonPath('results.0.message', 'Your account is banned, so this kill does not count.')
        ->assertJsonPath('ban.until', null);
    $this->getJson('/api/app/v1/session')->assertJsonPath('ban.until', null);
});

it('keeps the pilots of a banned account from reporting with another account', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);

    sendKill($this->second, ['SAMPLE_VEX', '101'], '2')
        ->assertJsonPath('results.0.status', 'ignored')
        ->assertJsonPath('ban.pilot', 'SAMPLE_VEX')
        ->assertJsonPath('ban.url', route('legal').'#rights')
        ->assertJsonPath('results.0.message', fn (string $why): bool => str_starts_with($why, 'This pilot is banned until '));

    // Only the name or only the number is the same. That can be somebody else, who has to show whose pilot it is.
    foreach (['Sample_Vex' => '555', 'Renamed_Vex' => '101'] as $name => $number) {
        sendKill($this->second, [$name, (string) $number], '2')->assertStatus(409)->assertJsonPath('error', 'name_taken')->assertJsonMissingPath('ban');
    }

    // The new name is theirs, as it would be if nobody were banned: anything else would tell them.
    expect(Kill::query()->count())->toBe(1)->and($this->second->players()->pluck('name')->all())->toBe(['Renamed_Vex']);
});

it('takes a number for the same on both servers where kills count, and on no test server', function (string $environment, bool $isHeld): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex);

    $answer = sendKill($this->second, ['Renamed_Vex', '101'], '2', environment: $environment);

    $isHeld ? $answer->assertStatus(409) : $answer->assertOk()->assertJsonMissingPath('ban');
})->with(['live' => ['LIVE', true], 'hotfix' => ['HOTFIX', true], 'test server' => ['PTU', false]]);

it('does not shut out a pilot whose name a banned account had claimed without proof', function (): void {
    // The forger has never been this pilot. The real one has another number, and proves on RSI who they are.
    sendKill($this->vex, ['Test-Maru', '666'], '1');
    ban($this->vex);
    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertStatus(409);

    provesPilot($this->maru, 'Test-Maru')->assertSessionHas('status', 'verify.done');

    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertJsonPath('results.0.status', 'recorded')->assertJsonMissingPath('ban');
    expect(AuditEntry::query()->where('action', AuditAction::PilotFromBanned)->sole())
        ->account_id->toBe($this->maru->id)->details->toBe(['banned' => $this->vex->id])
        ->and($this->vex->fresh()->isBanned())->toBeTrue();
});

it('does not shut out a pilot whose number a banned account had claimed', function (bool $hadProof): void {
    // The number stands in the log of everybody who has met the pilot.
    if ($hadProof) {
        provesPilot($this->vex, 'Sample_Vex');
    }

    sendKill($this->vex, ['Sample_Vex', '102'], '1');
    ban($this->vex);
    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertStatus(409);

    provesPilot($this->maru, 'Test-Maru');
    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertJsonPath('results.0.status', 'recorded')->assertJsonMissingPath('ban');
    sendKill($this->maru, ['Test-Maru', '102'], '3')->assertJsonPath('results.0.status', 'recorded');

    // It can be the banned person under a new name, so the admins read of it, once.
    expect(app(Pilots::class)->number('LIVE', '102')->player->name)->toBe('Test-Maru')
        ->and(AuditEntry::query()->where('action', AuditAction::PilotFromBanned)->sole())
        ->account_id->toBe($this->maru->id)->details->toBe(['banned' => $this->vex->id]);
})->with(['with a pilot of their own' => [true], 'with a made-up pilot' => [false]]);

it('lets a banned pilot confirm no kill, with whichever account', function (): void {
    sendKill($this->maru, ['Test-Maru', '102'], '1');
    ban($this->maru);
    $kill = sendKill($this->vex, ['Sample_Vex', '101'], '2')->json('results.0');

    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertJsonPath('results.0.status', 'ignored');
    sendKill($this->second, ['Test-Maru', '102'], '2')->assertJsonPath('results.0.status', 'ignored');

    expect($kill['status'])->toBe('recorded')
        ->and(Kill::query()->where('vehicle_id', '2')->sole())->standing->isConfirmed()->toBeFalse()->reports_count->toBe(1);
});

it('stores what others report about a banned pilot', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex);

    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertJsonPath('results.0.status', 'recorded')->assertJsonMissingPath('ban');
});

it('gives a pilot to nobody else that a banned account had shown to be its own, not even with the code in the profile', function (): void {
    provesPilot($this->vex, 'Sample_Vex');
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);

    // Without the code nobody finds out here who is banned.
    Http::fake(['robertsspaceindustries.com/*' => Http::response(rsiProfilePage(name: 'Sample_Vex'))]);
    $this->actingAs($this->second)->post('/verify', ['pilot' => 'sample_vex'])->assertSessionHas('error', 'verify.code_missing');
    provesPilot($this->second, 'Sample_Vex')->assertSessionHas('error', 'verify.banned');

    expect(app(Pilots::class)->find('Sample_Vex')->user_id)->toBe($this->vex->id);
    sendKill($this->second, ['Sample_Vex', '555'], '2')->assertStatus(409);
});

it('stays on a pilot that a second account shows to be its own, when name and number are the same', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex);

    provesPilot($this->second, 'Sample_Vex')->assertSessionHas('status', 'verify.done');

    sendKill($this->second, ['Sample_Vex', '101'], '2')->assertJsonPath('results.0.status', 'ignored')->assertJsonPath('ban.pilot', 'Sample_Vex');
    expect(AuditEntry::query()->where('action', AuditAction::PilotFromBanned)->sole()->account_id)->toBe($this->second->id);
});

it('remembers what happened during a ban when there has been another one since', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);
    $this->travel(30)->hours();
    ban($this->vex, BanLength::OneDay);
    $this->travel(30)->hours();

    // 60 hours have passed: banned from hour 0 to 24 and from 30 to 54.
    foreach ([[50, 'ignored'], [33, 'recorded'], [20, 'ignored'], [3, 'recorded']] as $number => [$hoursAgo, $status]) {
        sendKill($this->vex, ['Sample_Vex', '101'], (string) ($number + 2), minutesAgo: $hoursAgo * 60)->assertJsonPath('results.0.status', $status);
    }
});

it('counts nothing from the time of a ban when another account gets the pilot after it', function (): void {
    provesPilot($this->vex, 'Sample_Vex');
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);
    $this->travel(25)->hours();

    provesPilot($this->second, 'Sample_Vex')->assertSessionHas('status', 'verify.done');

    sendKill($this->second, ['Sample_Vex', '101'], '2', minutesAgo: 120)
        ->assertJsonPath('results.0.status', 'ignored')->assertJsonPath('results.0.message', 'This happened during a ban, so it does not count.');
    sendKill($this->second, ['Sample_Vex', '101'], '3')->assertJsonPath('results.0.status', 'recorded');
});

it('stays on a pilot that is removed from the board', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex);
    $this->artisan('pilots:remove', ['name' => 'Sample_Vex', '--force' => true])->assertSuccessful();

    sendKill($this->vex, ['Sample_Vex', '101'], '2')->assertJsonPath('results.0.status', 'ignored');
    // Nobody has the pilot now, and the board still knows it by a code made from the name.
    sendKill($this->second, ['Sample_Vex', '101'], '2')->assertJsonPath('results.0.status', 'ignored')->assertJsonPath('ban.pilot', 'Sample_Vex');
});

it('stays on a pilot that was removed from the board, whichever number a second account reports with', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex);
    $this->artisan('pilots:remove', ['name' => 'Sample_Vex', '--force' => true])->assertSuccessful();

    sendKill($this->second, ['Sample_Vex', '555'], '2')->assertStatus(409)->assertJsonPath('error', 'name_taken');
    sendKill($this->second, ['Sample_Vex', '900'], '2', environment: 'PTU')->assertStatus(409);
    expect(Kill::query()->count())->toBe(1);
});

it('holds a pilot that was removed from the board before the ban', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    $this->artisan('pilots:remove', ['name' => 'Sample_Vex', '--force' => true])->assertSuccessful();
    ban($this->vex);

    sendKill($this->second, ['Sample_Vex', '101'], '2')->assertJsonPath('results.0.status', 'ignored')->assertJsonPath('ban.pilot', 'Sample_Vex');
});

it('knows the person again who deletes the account after a ban and signs in anew', function (array $pilot, string $server): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);
    $this->travel(30)->hours();
    app(AccountRemoval::class)->remove($this->vex->fresh());
    $anew = User::factory()->create(['discord_id' => $this->vex->discord_id]);

    sendKill($anew, $pilot, '2', minutesAgo: 20 * 60, environment: $server)
        ->assertJsonPath('results.0.status', 'ignored')->assertJsonPath('results.0.message', 'This happened during a ban, so it does not count.');
    sendKill($anew, $pilot, '3', environment: $server)->assertJsonPath('results.0.status', 'recorded');
})->with([
    'the same pilot' => [['Sample_Vex', '101'], 'LIVE'],
    'on a test server' => [['Sample_Vex', '900'], 'PTU'],
    'renamed' => [['Renamed_Vex', '101'], 'LIVE'],
    'another pilot' => [['Vexs_Alt', '103'], 'LIVE'],
]);

it('answers about a pilot in the same words whether the account that has it is banned or not', function (array $pilot): void {
    provesPilot($this->vex, 'Sample_Vex');
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    sendKill($this->maru, ['Test-Maru', '102'], '2');
    $before = sendKill($this->second, $pilot, '3')->assertStatus(409)->json();
    ban($this->vex);

    expect(sendKill($this->second, $pilot, '3')->assertStatus(409)->json())->toBe($before);
})->with([
    'spelled differently' => [['SAMPLE_VEX', '555']],
    'a new name' => [['Renamed_Vex', '101']],
    'the name of somebody else' => [['Test-Maru', '101']],
]);

it('writes a renamed pilot into the log, whoever has named it first and after the ban too', function (bool $isOver): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);
    // Somebody else's app has read the new name with this number.
    $renamed = app(Pilots::class)->findOrCreate('Renamed_Vex');
    app(Pilots::class)->learn('HOTFIX', '101', $renamed, confirmed: false);
    $this->travel($isOver ? 30 : 1)->hours();
    provesPilot($this->second, 'Renamed_Vex')->assertSessionHas('status', 'verify.done');

    sendKill($this->second, ['Renamed_Vex', '101'], '2', environment: 'HOTFIX')->assertJsonPath('results.0.status', 'recorded');
    sendKill($this->second, ['Renamed_Vex', '101'], '3', environment: 'HOTFIX')->assertJsonPath('results.0.status', 'recorded');

    expect(AuditEntry::query()->where('action', AuditAction::PilotFromBanned)->sole())
        ->account_id->toBe($this->second->id)->details->toBe(['banned' => $this->vex->id]);
})->with(['during the ban' => [false], 'after it' => [true]]);

it('does not stop a pilot who had the number before a banned account took it on the other server', function (): void {
    sendKill($this->maru, ['Test-Maru', '102'], '1');
    sendKill($this->vex, ['Sample_Vex', '102'], '2', environment: 'HOTFIX');
    ban($this->vex);

    sendKill($this->maru, ['Test-Maru', '102'], '3')->assertJsonPath('results.0.status', 'recorded');
});

it('decides by what is stored, not by an account that was read before', function (): void {
    $before = $this->vex->fresh();
    ban($this->vex, BanLength::OneWeek);

    app(AccountRemoval::class)->remove($before);
    expect($this->vex->fresh())->not->toBeNull()->isBanned()->toBeTrue();

    $banned = $this->vex->fresh();
    app(Moderation::class)->unban($this->vex->fresh());
    app(Bans::class)->put($banned, null);
    expect($this->vex->fresh()->isBanned())->toBeTrue()->and(Ban::query()->where('user_id', $this->vex->id)->count())->toBe(1);
});

it('gives no pilot to somebody who is banned while RSI answers', function (): void {
    $this->vex->forceFill(['rsi_code' => 'ABCDEFGHJK'])->save();
    Http::fake(['robertsspaceindustries.com/*' => function () {
        ban($this->vex);

        return Http::response(rsiProfilePage(name: 'Vexs_Alt', bio: '[sc-killboard:ABCDEFGHJK]'));
    }]);

    $this->actingAs($this->vex->fresh(), 'web')->post('/verify', ['pilot' => 'Vexs_Alt'])
        ->assertRedirect(route('account'))->assertSessionHas('error', 'banned');

    expect(app(Pilots::class)->find('Vexs_Alt')?->user_id)->toBeNull();
});

it('lets go of a pilot when an admin gives it back, and keeps the account banned', function (): void {
    sendKill($this->vex, ['Test-Maru', '102'], '1');
    ban($this->vex);
    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertJsonPath('ban.pilot', 'Test-Maru');

    app(Moderation::class)->release(app(Pilots::class)->find('Test-Maru'));

    sendKill($this->maru, ['Test-Maru', '102'], '2')->assertJsonPath('results.0.status', 'recorded');
    sendKill($this->vex, ['Test-Maru', '102'], '3')->assertJsonPath('results.0.status', 'ignored')->assertJsonPath('ban.pilot', null);
});

it('is forgotten when no kill from that time can be reported any more', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);
    ban($this->maru);
    $days = (int) config('killboard.ingest.max_age_days');

    $this->travel(2)->days();
    app(Bans::class)->forget();
    expect($this->vex->fresh())->banned_at->toBeNull()->banned_until->toBeNull()
        ->and(Ban::query()->where('user_id', $this->vex->id)->count())->toBe(2);

    $this->travel($days + 1)->days();
    app(Bans::class)->forget();
    expect(Ban::query()->pluck('user_id')->all())->toBe([$this->maru->id])->and($this->maru->fresh()->isBanned())->toBeTrue();
});

it('takes over the bans from the version before, and gives them back', function (): void {
    $migration = require database_path('migrations/2026_12_22_000003_create_discord_and_admin_tables.php');
    // Taken back first, as a rollback does: they build on the tables of the other.
    $handover = require database_path('migrations/2026_12_23_000002_let_players_hand_over_discord_channels.php');
    $later = require database_path('migrations/2026_12_23_000001_let_players_share_discord_channels.php');
    $handover->down();
    $later->down();
    $migration->down();
    DB::table('users')->where('id', $this->vex->id)->update(['banned_at' => now()->subDay()]);
    $migration->up();
    $later->up();
    $handover->up();

    sendKill($this->vex, ['Sample_Vex', '101'], '1')->assertJsonPath('ban.until', null);
    expect(Ban::query()->sole())->user_id->toBe($this->vex->id)->player_id->toBeNull()->person->toBe($this->vex->limitKey());

    // The version before knows no end. Who may play again must not be banned for good by it.
    ban($this->maru, BanLength::OneDay);
    $this->travel(25)->hours();
    $handover->down();
    $later->down();
    $migration->down();
    expect(DB::table('users')->whereNotNull('banned_at')->pluck('id')->all())->toBe([$this->vex->id]);
});

it('ends by itself, and what happened during it still does not count', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex, BanLength::OneDay);
    $this->travel(24)->hours();

    expect($this->vex->fresh()->isBanned())->toBeFalse();
    $this->actingAs($this->vex->fresh())->get('/kills')->assertInertia(fn ($page) => $page->missing('auth.ban'));
    sendKill($this->vex, ['Sample_Vex', '101'], '2', minutesAgo: 10)
        ->assertJsonPath('results.0.status', 'ignored')
        ->assertJsonPath('results.0.message', 'This happened during a ban, so it does not count.')
        ->assertJsonMissingPath('ban');
    sendKill($this->second, ['Renamed_Vex', '101'], '3', minutesAgo: 10)->assertStatus(409);
    sendKill($this->vex, ['Sample_Vex', '101'], '4')->assertJsonPath('results.0.status', 'recorded');
    // Before the ban, and only sent now.
    sendKill($this->vex, ['Sample_Vex', '101'], '5', minutesAgo: 24 * 60 + 5)->assertJsonPath('results.0.status', 'recorded');
    $this->getJson('/api/app/v1/session')->assertJsonPath('ban', null);
});

it('leaves no trace when it is taken back', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    ban($this->vex);
    $this->travel(1)->hours();
    app(Moderation::class)->unban($this->vex->fresh());

    sendKill($this->vex, ['Sample_Vex', '101'], '2', minutesAgo: 30)->assertJsonPath('results.0.status', 'recorded');
});

it('changes how long somebody is banned, from now on, and keeps when it began', function (): void {
    ban($this->vex);
    $began = $this->vex->fresh()->banned_at;
    $this->travel(2)->days();
    ban($this->vex, BanLength::ThreeDays);

    expect($this->vex->fresh())->banned_at->toEqual($began)->banned_until->toEqual(now()->addDays(3));
});

it('lets a banned person look at everything and change nothing on the board', function (): void {
    ban($this->vex);
    $this->actingAs($this->vex->fresh());

    $this->get('/account')->assertOk()->assertInertia(fn ($page) => $page->where('auth.ban', ['until' => null]));
    $this->post('/verify', ['pilot' => 'Sample_Vex'])->assertRedirect(route('account'))->assertSessionHas('error', 'banned');
    $this->post('/feedback', ['kind' => 'bug', 'text' => 'Let me in again'])->assertRedirect(route('account'))->assertSessionHas('error', 'banned');
    $this->get('/account/discord/choose')->assertRedirect(route('account'))->assertSessionHas('error', 'banned');
});

it('outlives the account when its owner deletes it, with nothing about the person but what it needs', function (): void {
    sendKill($this->vex, ['Sample_Vex', '101'], '1');
    $this->vex->forceFill(['avatar' => 'https://cdn.discordapp.com/avatars/1/a.webp', 'rsi_code' => 'ABCDEFGHJK'])->save();
    ban($this->vex, BanLength::OneDay);

    $this->actingAs($this->vex->fresh(), 'web')->delete('/account')->assertRedirect(route('home'));

    $this->assertGuest('web');
    expect($this->vex->fresh())
        ->name->toBe('Deleted account')->avatar->toBeNull()->rsi_code->toBeNull()->closed_at->not->toBeNull()
        ->discord_id->toBe($this->vex->discord_id)->isBanned()->toBeTrue()
        ->and($this->vex->tokens()->count())->toBe(0);
    sendKill($this->second, ['Sample_Vex', '101'], '2')->assertJsonPath('ban.pilot', 'Sample_Vex');

    app(AccountRemoval::class)->finish();
    expect($this->vex->fresh())->not->toBeNull();

    $this->travel(25)->hours();
    app(AccountRemoval::class)->finish();
    expect($this->vex->fresh())->toBeNull()
        ->and(app(Pilots::class)->find('Sample_Vex')->user_id)->toBeNull()
        ->and(KillReport::query()->sole())->user_id->toBeNull()->former_account->not->toBeNull();
});

it('deletes what is left of a closed account when its ban is taken back', function (): void {
    ban($this->vex);
    app(AccountRemoval::class)->remove($this->vex->fresh());
    app(Moderation::class)->unban($this->vex->fresh());

    app(AccountRemoval::class)->finish();

    expect($this->vex->fresh())->toBeNull()->and($this->maru->fresh())->not->toBeNull();
});

it('says in the language of the app why a kill does not count', function (string $locale): void {
    ban($this->vex, BanLength::OneDay);

    sendKill($this->vex, ['Sample_Vex', '101'], '1', language: $locale)
        ->assertJsonPath('results.0.message', fn (string $why): bool => str_contains($why, ' UTC') && ! str_contains($why, '{'));
})->with(['en', 'de', 'zh-TW']);
