<?php

use App\Jobs\CopyInstaller;
use App\Jobs\RefreshAppReleases;
use App\Models\AppLink;
use App\Services\AppReleases;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

const GITHUB_RELEASES = 'api.github.com/repos/enigm4ticcode/sc-killboard/releases*';
const INSTALLER_COPY = 'account.r2.example.com/sample-bucket/SC-Killboard-Setup-0.3.0.exe';

beforeEach(function (): void {
    // What fly.toml says, which stands in until GitHub has answered.
    config()->set('killboard.app', [...config('killboard.app'), 'version' => '0.2.0', 'download_url' => 'https://example.com/SC-Killboard-Setup-0.2.0.exe', 'minimum_version' => '0.1.0']);
});

/**
 * The installer of a release as GitHub's API lists it, with the SHA-256 GitHub computed.
 *
 * @return array<string, mixed>
 */
function installerAsset(string $version, array $changes = []): array
{
    return [
        'name' => "SC-Killboard-Setup-{$version}.exe",
        'state' => 'uploaded',
        'browser_download_url' => "https://github.com/enigm4ticcode/sc-killboard/releases/download/windows-v{$version}/SC-Killboard-Setup-{$version}.exe",
        'digest' => 'sha256:'.hash('sha256', "installer {$version}"),
        ...$changes,
    ];
}

/**
 * A release as .github/workflows/windows-app.yml publishes it.
 *
 * @return array<string, mixed>
 */
function githubRelease(string $version, string $kind = 'optional', array $changes = []): array
{
    return [
        'tag_name' => "windows-v{$version}",
        'draft' => false,
        'prerelease' => false,
        'body' => "Download SC-Killboard-Setup-{$version}.exe and open it.\n\nUpdate: {$kind}",
        'assets' => [
            installerAsset($version),
            ['name' => "SC-Killboard-Setup-{$version}.exe.sha256", 'state' => 'uploaded', 'browser_download_url' => "https://github.com/enigm4ticcode/sc-killboard/releases/download/windows-v{$version}/SC-Killboard-Setup-{$version}.exe.sha256", 'digest' => 'sha256:'.str_repeat('0', 64)],
        ],
        ...$changes,
    ];
}

it('tells any app the newest version, its installer and the installer’s checksum', function (): void {
    // GitHub lists the newest release first; a fix for an older version can come after a newer one.
    Http::fake([GITHUB_RELEASES => Http::response([githubRelease('0.2.1'), githubRelease('0.3.0'), githubRelease('0.2.0')])]);

    RefreshAppReleases::dispatchSync();

    $this->getJson('/api/app/v1/release')
        ->assertOk()
        ->assertExactJson([
            'version' => '0.3.0',
            'url' => 'https://github.com/enigm4ticcode/sc-killboard/releases/download/windows-v0.3.0/SC-Killboard-Setup-0.3.0.exe',
            'sha256' => hash('sha256', 'installer 0.3.0'),
            'minimum_version' => '0.1.0',
            'page_url' => route('app'),
        ]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.github.com/repos/enigm4ticcode/sc-killboard/releases?per_page=100'
        && $request->hasHeader('Accept', 'application/vnd.github+json'));
});

it('offers only a published release of the app whose installer has a checksum', function (array $changes): void {
    Http::fake([GITHUB_RELEASES => Http::response([githubRelease('0.3.0', changes: $changes), githubRelease('0.2.5')])]);

    RefreshAppReleases::dispatchSync();

    $this->getJson('/api/app/v1/release')->assertJson(['version' => '0.2.5', 'sha256' => hash('sha256', 'installer 0.2.5')]);
})->with([
    'a draft' => [['draft' => true]],
    'a test version' => [['prerelease' => true]],
    'another program' => [['tag_name' => 'mcp-v0.3.0']],
    'no installer' => [['assets' => []]],
    'an installer still uploading' => [['assets' => [installerAsset('0.3.0', ['state' => 'starter'])]]],
    'no checksum' => [['assets' => [installerAsset('0.3.0', ['digest' => null])]]],
    'an address without encryption' => [['assets' => [installerAsset('0.3.0', ['browser_download_url' => 'http://example.com/SC-Killboard-Setup-0.3.0.exe'])]]],
]);

it('names the version in fly.toml, without a checksum, until GitHub has named a release', function (): void {
    $answer = [
        'version' => '0.2.0',
        'url' => 'https://example.com/SC-Killboard-Setup-0.2.0.exe',
        'sha256' => null,
        'minimum_version' => '0.1.0',
        'page_url' => route('app'),
    ];
    $this->getJson('/api/app/v1/release')->assertOk()->assertExactJson($answer);

    Http::fake([GITHUB_RELEASES => Http::response([githubRelease('0.3.0', changes: ['draft' => true])])]);
    RefreshAppReleases::dispatchSync();

    $this->getJson('/api/app/v1/release')->assertExactJson($answer);
});

it('keeps the last answer while GitHub cannot be reached or answers nonsense', function (): void {
    Http::fakeSequence(GITHUB_RELEASES)
        ->push([githubRelease('0.3.0', 'forced')])
        ->push('', 500)
        ->pushFailedConnection()
        ->push(['message' => 'API rate limit exceeded']);

    RefreshAppReleases::dispatchSync();
    $this->travel(1)->day();

    expect(fn () => app(AppReleases::class)->refresh())->toThrow(RequestException::class)
        ->and(fn () => app(AppReleases::class)->refresh())->toThrow(ConnectionException::class)
        ->and(fn () => app(AppReleases::class)->refresh())->toThrow(UnexpectedValueException::class);

    $this->getJson('/api/app/v1/release')->assertJson(['version' => '0.3.0', 'minimum_version' => '0.3.0']);
});

it('never asks GitHub while an app or a visitor waits', function (): void {
    Http::fake([GITHUB_RELEASES => Http::response([githubRelease('0.3.0')])]);

    $this->getJson('/api/app/v1/release')->assertOk();
    $this->postJson('/api/app/v1/links', ['device_name' => 'Test-PC', 'app_version' => '0.2.0', 'public_key' => base64_encode(random_bytes(32))])->assertCreated();
    $this->withoutVite()->get('/app')->assertOk();

    Http::assertNothingSent();
});

it('makes every older app update once a release is marked forced', function (): void {
    Http::fake([GITHUB_RELEASES => Http::response([
        githubRelease('0.4.0'),
        githubRelease('0.3.0', 'forced'),
        githubRelease('0.2.0', 'forced'),
    ])]);

    RefreshAppReleases::dispatchSync();

    $this->getJson('/api/app/v1/release')->assertJson(['version' => '0.4.0', 'minimum_version' => '0.3.0']);
    $this->postJson('/api/app/v1/links', ['device_name' => 'Test-PC', 'app_version' => '0.2.9'])
        ->assertStatus(426)
        ->assertJson(['error' => 'update_required', 'latest' => ['version' => '0.4.0', 'url' => installerAsset('0.4.0')['browser_download_url']]]);

    expect(AppLink::query()->count())->toBe(0);
});

it('asks no app for a version that is not out yet', function (string $minimum, string $expected): void {
    config()->set('killboard.app.minimum_version', $minimum);
    Http::fake([GITHUB_RELEASES => Http::response([githubRelease('0.4.0'), githubRelease('0.3.0', 'forced')])]);

    RefreshAppReleases::dispatchSync();

    $this->getJson('/api/app/v1/release')->assertJson(['minimum_version' => $expected]);
})->with([
    'fly.toml asks for more than the forced release' => ['0.3.5', '0.3.5'],
    'fly.toml asks for more than the newest release' => ['0.5.0', '0.4.0'],
]);

it('shows the newest release on the download page', function (): void {
    Http::fake([GITHUB_RELEASES => Http::response([githubRelease('0.3.0')])]);

    RefreshAppReleases::dispatchSync();

    $this->withoutVite()->get('/app')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('release', ['version' => '0.3.0', 'url' => installerAsset('0.3.0')['browser_download_url']]));
});

describe('the copy for the Microsoft Store', function (): void {
    beforeEach(function (): void {
        config()->set('services.pictures', ['endpoint' => 'https://account.r2.example.com', 'key' => 'test-key', 'secret' => 'test-secret']);
        config()->set('killboard.pictures.bucket', 'sample-bucket');
    });

    it('is the very installer from GitHub, under an address that never changes', function (): void {
        Http::fake([
            GITHUB_RELEASES => Http::response([githubRelease('0.3.0'), githubRelease('0.2.0')]),
            'github.com/*' => Http::response('installer 0.3.0'),
            INSTALLER_COPY => Http::sequence()->push('', 404)->push('')->push(''),
        ]);

        RefreshAppReleases::dispatchSync();
        RefreshAppReleases::dispatchSync();

        // The second time the copy is there, and nothing is downloaded or written again.
        expect(Http::recorded(fn (Request $request): bool => ! str_contains($request->url(), 'api.github.com'))->map(fn (array $pair): string => $pair[0]->method().' '.$pair[0]->url())->values()->all())->toBe([
            'HEAD https://'.INSTALLER_COPY,
            'GET '.installerAsset('0.3.0')['browser_download_url'],
            'PUT https://'.INSTALLER_COPY,
            'HEAD https://'.INSTALLER_COPY,
        ]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->body() === 'installer 0.3.0'
            && $request->hasHeader('If-None-Match', '*')
            && $request->hasHeader('x-amz-content-sha256', hash('sha256', 'installer 0.3.0')));
    });

    it('is not made from a file that does not match its checksum', function (): void {
        Http::fake([
            GITHUB_RELEASES => Http::response([githubRelease('0.3.0')]),
            'github.com/*' => Http::response('something else'),
            INSTALLER_COPY => Http::response('', 404),
        ]);

        expect(fn () => RefreshAppReleases::dispatchSync())->toThrow(UnexpectedValueException::class);

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
        $this->getJson('/api/app/v1/release')->assertJson(['version' => '0.3.0']);
    });

    it('is left as it is when another machine was faster', function (): void {
        Http::fake([INSTALLER_COPY => Http::sequence()->push('', 404)->push('', 412), 'github.com/*' => Http::response('installer 0.3.0')]);

        CopyInstaller::dispatchSync('0.3.0', installerAsset('0.3.0')['browser_download_url'], hash('sha256', 'installer 0.3.0'));

        Http::assertSentCount(3);
    });

    it('fails loudly when the bucket refuses it', function (array $answers): void {
        Http::fake([INSTALLER_COPY => Http::sequence($answers), 'github.com/*' => Http::response('installer 0.3.0')]);

        expect(fn () => CopyInstaller::dispatchSync('0.3.0', installerAsset('0.3.0')['browser_download_url'], hash('sha256', 'installer 0.3.0')))
            ->toThrow(RequestException::class);
    })->with([
        'at the question' => fn (): array => [Http::response('', 403)],
        'at the upload' => fn (): array => [Http::response('', 404), Http::response('', 503)],
    ]);
});

it('asks GitHub every ten minutes, from one machine', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->firstOrFail(fn (Event $event): bool => $event->description === RefreshAppReleases::class);

    expect($event->expression)->toBe('*/10 * * * *')
        ->and($event->onOneServer)->toBeTrue();
});

it('lets one address ask thirty times a minute', function (): void {
    $this->freezeTime();

    foreach (range(1, 30) as $check) {
        $this->getJson('/api/app/v1/release')->assertOk();
    }

    $this->getJson('/api/app/v1/release')->assertTooManyRequests();
});
