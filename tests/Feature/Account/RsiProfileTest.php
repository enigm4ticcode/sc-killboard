<?php

use App\Jobs\RefreshPlayerProfile;
use App\Models\Organization;
use App\Models\Player;
use App\Services\Rsi\CitizenPage;
use App\Services\Rsi\RsiUnreachable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const SAMPLE_PROFILE = 'https://robertsspaceindustries.com/en/citizens/Sample_Vex';

it('reads the picture, the bio and the main organization', function (): void {
    Http::fake(['robertsspaceindustries.com/en/citizens/sample_vex' => Http::response(
        rsiProfilePage(organization: VISIBLE_ORGANIZATION, bio: 'Hello [sc-killboard:ABCDEFGHJK]'),
    )]);

    $profile = app(CitizenPage::class)->find('sample_vex');

    expect($profile->name)->toBe('Sample_Vex')
        ->and($profile->avatar)->toBe('https://robertsspaceindustries.com/media/def456/heap_infobox/Face.jpg')
        ->and($profile->bio)->toContain('Hello [sc-killboard:ABCDEFGHJK]')
        ->and($profile->organization)->toBe([
            'sid' => 'TESTORG',
            'name' => 'Test & Company',
            'logo' => 'https://robertsspaceindustries.com/media/abc123/heap_infobox/Test-Logo.png',
        ]);
});

it('says who it is', function (): void {
    config()->set('killboard.user_agent', 'Killboard-Test/1.0');
    Http::fake([SAMPLE_PROFILE => Http::response(rsiProfilePage())]);

    app(CitizenPage::class)->find('Sample_Vex');

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('User-Agent', 'Killboard-Test/1.0'));
    Http::assertSentCount(1);
});

it('sees no organization when there is none or the pilot hides it', function (string $box): void {
    Http::fake([SAMPLE_PROFILE => Http::response(rsiProfilePage(organization: $box))]);

    expect(app(CitizenPage::class)->find('Sample_Vex')->organization)->toBeNull();
})->with([
    'none' => '<div class="main-org right-col visibility-"><div class="empty">NO MAIN ORG FOUND IN PUBLIC RECORDS</div></div>',
    // RSI leaves the link and the logo in the page of a hidden organization.
    'hidden' => str_replace('visibility-V', 'visibility-H', VISIBLE_ORGANIZATION),
    'redacted' => str_replace('visibility-V', 'visibility-R', VISIBLE_ORGANIZATION),
]);

it('takes pictures only from RSI itself', function (string $source, ?string $expected): void {
    Http::fake([SAMPLE_PROFILE => Http::response(rsiProfilePage(avatar: $source))]);

    expect(app(CitizenPage::class)->find('Sample_Vex')->avatar)->toBe($expected);
})->with([
    'media host' => ['https://media.robertsspaceindustries.com/abc/face.png', 'https://media.robertsspaceindustries.com/abc/face.png'],
    // Where RSI keeps newer uploads since December 2026.
    'newer host' => ['https://theverse.robertsspaceindustries.com/abc123/heap_infobox.jfif', 'https://theverse.robertsspaceindustries.com/abc123/heap_infobox.jfif'],
    'without scheme' => ['//media.robertsspaceindustries.com/abc/face.png', 'https://media.robertsspaceindustries.com/abc/face.png'],
    'none' => ['', null],
    'default figure' => ['/rsi/static/images/account/avatar_default_big.jpg', null],
    'another site' => ['https://example.com/face.png', null],
    'a lookalike' => ['https://robertsspaceindustries.com.example.com/face.png', null],
    'another lookalike' => ['https://notrobertsspaceindustries.com/face.png', null],
    'not encrypted' => ['http://robertsspaceindustries.com/face.png', null],
    'a script' => ['javascript:alert(1)', null],
    'too long to store' => ['/media/'.str_repeat('x', 300).'.png', null],
]);

it('knows "no such pilot" from "RSI did not answer"', function (): void {
    Http::fake([SAMPLE_PROFILE => Http::response('', 404)]);

    expect(app(CitizenPage::class)->find('Sample_Vex'))->toBeNull();
});

it('does not guess when the answer is not a profile', function (Closure $answer): void {
    Http::fake([SAMPLE_PROFILE => $answer]);

    expect(fn () => app(CitizenPage::class)->find('Sample_Vex'))->toThrow(RsiUnreachable::class);
})->with('rsi outages');

it('stores what the profile shows', function (): void {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG', 'name' => 'Old Name', 'icon' => 'https://robertsspaceindustries.com/media/old.png']);
    $player = Player::factory()->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    Http::fake([SAMPLE_PROFILE => Http::response(rsiProfilePage(organization: VISIBLE_ORGANIZATION))]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->fresh())
        ->avatar->toBe('https://robertsspaceindustries.com/media/def456/heap_infobox/Face.jpg')
        ->organization_id->toBe($organization->id)
        ->profile_checked_at->not->toBeNull()
        ->and(Organization::query()->sole())
        ->name->toBe('Test & Company')
        ->icon->toBe('https://robertsspaceindustries.com/media/abc123/heap_infobox/Test-Logo.png');
});

it('follows a pilot who left or hid the organization', function (): void {
    $player = Player::factory()->for(Organization::factory())->create(['name' => 'Sample_Vex']);
    Http::fake([SAMPLE_PROFILE => Http::response(rsiProfilePage())]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->fresh()->organization_id)->toBeNull()
        ->and(Organization::query()->count())->toBe(1);
});

it('changes nothing while RSI is down', function (Closure $answer): void {
    $player = Player::factory()->for(Organization::factory())->create([
        'name' => 'Sample_Vex', 'avatar' => 'https://robertsspaceindustries.com/media/old.png', 'profile_checked_at' => now()->subMonth(),
    ]);
    $before = $player->fresh()->getAttributes();
    Http::fake([SAMPLE_PROFILE => $answer]);

    expect(fn () => RefreshPlayerProfile::dispatchSync($player))->toThrow(RsiUnreachable::class)
        ->and($player->fresh()->getAttributes())->toBe($before);
})->with('rsi failures');

it('keeps what it knows about a pilot RSI no longer has', function (): void {
    $player = Player::factory()->for(Organization::factory())->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    Http::fake([SAMPLE_PROFILE => Http::response('', 404)]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->fresh())->organization_id->not->toBeNull()->profile_checked_at->not->toBeNull();
});

/**
 * Answers after which the look-up of a pilot is tried again soon, as a job that failed.
 *
 * @return array<string, array{Closure}>
 */
function rsiFailures(): array
{
    return [
        'no connection' => [fn () => throw new ConnectionException('made-up outage')],
        'server error' => [fn () => Http::response('', 500)],
        'refused' => [fn () => Http::response('', 403)],
        'another page' => [fn () => Http::response('<html><body><h1>Please wait</h1></body></html>')],
        'empty page' => [fn () => Http::response('')],
        'profile of another pilot' => [fn () => Http::response(rsiProfilePage(name: 'Example_Orrin'))],
        'changed layout' => [fn () => Http::response(rsiProfilePage(organization: '<div class="main-org visibility-V"><b>Test Org</b></div>'))],
        'no organization box' => [fn () => Http::response(rsiProfilePage(organization: ''))],
    ];
}

dataset('rsi failures', rsiFailures());

// After "service unavailable" a look-up waits with everybody else and has not failed (Pictures\PoliteToRsiTest).
dataset('rsi outages', [...rsiFailures(), 'maintenance' => [fn () => Http::response('<h1>Maintenance</h1>', 503)]]);
