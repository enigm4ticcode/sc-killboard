<?php

use App\Http\Middleware\SecurityHeaders;
use App\Jobs\DiscardPicture;
use App\Jobs\RefreshPlayerProfile;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\User;
use App\Services\Kills\Moderation;
use App\Services\Pictures\PictureMaker;
use App\Services\Pictures\Pictures;
use App\Services\Pictures\PictureStore;
use App\Services\Rsi\Pace;
use App\Services\Rsi\RsiUnreachable;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

/*
| The site shows its own small copies of pilots' pictures and organizations' emblems. The pilot, the organization
| and their pictures are made up. A request that a test does not expect fails it (tests/Pest.php).
*/

const OLD_FACE = 'https://robertsspaceindustries.com/media/old111/heap_infobox/Old.jpg';

beforeEach(function (): void {
    $this->withoutVite();
    setUpPictureBucket();
});

/**
 * The name the site gives the copy it makes of this picture.
 */
function copyOf(string $picture): string
{
    return substr(hash('sha256', (string) app(PictureMaker::class)->make($picture)), 0, 32);
}

/**
 * A pilot who already has a copy, made from the picture at OLD_FACE.
 *
 * @param  array<string, mixed>  $attributes
 */
function pilotWithCopy(array $attributes = []): Player
{
    return Player::factory()->create([
        'name' => 'Sample_Vex', 'avatar' => OLD_FACE, 'picture_source' => OLD_FACE, 'picture_hash' => SAMPLE_COPY, 'profile_checked_at' => now()->subDays(31), ...$attributes,
    ]);
}

function catchUpTask(): Event
{
    return collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event): bool => str_contains((string) $event->command, 'pictures:catch-up'));
}

it('keeps its own small copy of a pilot\'s picture and of their organization\'s emblem', function (): void {
    $player = Player::factory()->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    fakeRsiAndBucket([
        'robertsspaceindustries.com/en/citizens/*' => Http::response(rsiProfilePage(organization: VISIBLE_ORGANIZATION)),
        SAMPLE_FACE => Http::response($face = samplePicture(400, 300)),
        SAMPLE_EMBLEM => Http::response($emblem = samplePicture(120, 120, red: 200)),
    ]);

    RefreshPlayerProfile::dispatchSync($player);

    $organization = Organization::query()->sole();
    expect($player->refresh())->picture_hash->toBe(copyOf($face))->picture_source->toBe(SAMPLE_FACE)
        ->and($organization)->picture_hash->toBe(copyOf($emblem))->picture_source->toBe(SAMPLE_EMBLEM)
        ->and(askedOfRsi())->toBe(['https://robertsspaceindustries.com/en/citizens/Sample_Vex', SAMPLE_FACE, SAMPLE_EMBLEM])
        ->and(sentToBucket())->toBe(['PUT pilots/'.copyOf($face).'.webp', 'PUT organizations/'.copyOf($emblem).'.webp']);

    [$ofPilot, $ofOrganization] = Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->map(fn (array $pair): Request => $pair[0])->values();

    // Square, never wider than 160 pixels, never made bigger, and named after its own bytes.
    expect(array_slice(getimagesizefromstring($ofPilot->body()), 0, 2))->toBe([160, 160])
        ->and(getimagesizefromstring($ofPilot->body())['mime'])->toBe('image/webp')
        ->and(array_slice(getimagesizefromstring($ofOrganization->body()), 0, 2))->toBe([120, 120])
        ->and(substr(hash('sha256', $ofPilot->body()), 0, 32))->toBe($player->picture_hash)
        ->and($ofPilot->header('Content-Type'))->toBe(['image/webp'])
        // A year in browsers, and a day in Cloudflare's cache, which would else hand out a deleted file for as long.
        ->and($ofPilot->header('Cache-Control'))->toBe(['public, max-age=31536000, s-maxage=86400, immutable'])
        ->and($ofPilot->header('x-amz-content-sha256'))->toBe([hash('sha256', $ofPilot->body())])
        ->and($ofPilot->header('Authorization')[0])->toStartWith('AWS4-HMAC-SHA256 Credential=test-key/');
});

it('downloads nothing when a later look-up names the same address', function (): void {
    $player = pilotWithCopy(['avatar' => SAMPLE_FACE, 'picture_source' => SAMPLE_FACE]);
    Http::fake(['robertsspaceindustries.com/en/citizens/*' => Http::response(rsiProfilePage())]);

    RefreshPlayerProfile::dispatchSync($player);

    expect(askedOfRsi())->toBe(['https://robertsspaceindustries.com/en/citizens/Sample_Vex'])
        ->and($player->refresh())->picture_hash->toBe(SAMPLE_COPY)->profile_checked_at->not->toBeNull();
});

it('makes a new copy when the profile names another address, and only then deletes the old one', function (bool $shared): void {
    $player = pilotWithCopy();
    Player::factory()->create(['picture_hash' => $shared ? SAMPLE_COPY : null]);
    fakeRsiAndBucket([SAMPLE_FACE => Http::response($face = samplePicture())]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->refresh())->picture_hash->toBe(copyOf($face))->picture_source->toBe(SAMPLE_FACE)
        ->and(sentToBucket())->toBe(['PUT pilots/'.copyOf($face).'.webp', ...($shared ? [] : ['DELETE pilots/'.SAMPLE_COPY.'.webp'])]);
})->with(['nobody else shows the old one' => false, 'another pilot shows the old one too' => true]);

it('uploads nothing when another pilot already shows the very same picture', function (): void {
    Player::factory()->create(['picture_hash' => copyOf($face = samplePicture())]);
    $player = Player::factory()->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    fakeRsiAndBucket([SAMPLE_FACE => Http::response($face)]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->refresh()->picture_hash)->toBe(copyOf($face))->and(sentToBucket())->toBe([]);
});

it('stores nothing for the pictures RSI shows where nobody uploaded one, and lets go of the copy from before', function (): void {
    $player = pilotWithCopy();
    $stockEmblem = str_replace('/media/abc123/heap_infobox/Test-Logo.png', '/rsi/static/images/organization/defaults/thumbnail/generic.png', VISIBLE_ORGANIZATION);
    fakeRsiAndBucket(['robertsspaceindustries.com/en/citizens/*' => Http::response(
        rsiProfilePage(avatar: 'https://cdn.robertsspaceindustries.com/static/images/account/avatar_default_big.jpg', organization: $stockEmblem),
    )]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->refresh())->avatar->toBeNull()->picture_hash->toBeNull()->picture_source->toBeNull()
        ->and(Organization::query()->sole())->icon->toBeNull()->picture_hash->toBeNull()
        ->and(askedOfRsi())->toHaveCount(1)
        ->and(sentToBucket())->toBe(['DELETE pilots/'.SAMPLE_COPY.'.webp']);
});

it('shows the letter for what it cannot use, and does not ask for it again', function (Closure $answer): void {
    $player = pilotWithCopy();
    fakeRsiAndBucket([SAMPLE_FACE => $answer()]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->refresh())->picture_hash->toBeNull()->picture_source->toBe(SAMPLE_FACE)
        ->and($this->get('/players/Sample_Vex')->inertiaProps('pilot.avatar'))->toBeNull()
        ->and(sentToBucket())->toBe(['DELETE pilots/'.SAMPLE_COPY.'.webp']);

    $player->update(['profile_checked_at' => now()->subDays(31)]);
    RefreshPlayerProfile::dispatchSync($player);
    $this->artisan('pictures:catch-up');

    expect(array_count_values(askedOfRsi())[SAMPLE_FACE])->toBe(1);
})->with([
    'not found' => [fn () => Http::response('', 404)],
    'gone' => [fn () => Http::response('', 410)],
    'an SVG' => [fn () => Http::response('<svg xmlns="http://www.w3.org/2000/svg" width="165" height="165"><script>1</script></svg>')],
    'an SVG that begins as XML does' => [fn () => Http::response("<?xml version=\"1.0\"?>\n<!-- made up -->\n<svg xmlns=\"http://www.w3.org/2000/svg\"><script>1</script></svg>")],
    // The header of a PNG that announces 50,000 by 50,000 pixels, and one with nothing behind it.
    'a decompression bomb' => [fn () => Http::response("\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 50000, 50000, 8, 2, 0, 0, 0).pack('N', 0))],
    'a header only' => [fn () => Http::response("\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 165, 165, 8, 2, 0, 0, 0).pack('N', 0))],
    'a speck' => [fn () => Http::response(samplePicture(8, 8))],
    'far too many bytes' => [fn () => Http::response(samplePicture().str_repeat('x', 2 * 1024 * 1024))],
]);

it('keeps the copy it has when RSI gives no clear answer about a picture, and leaves that address alone for a while', function (Closure $answer): void {
    $player = pilotWithCopy();
    $failures = 2;
    fakeRsiAndBucket([SAMPLE_FACE => function () use ($answer, &$failures) {
        if ($failures-- > 0) {
            return $answer();
        }

        // RSI is well again, and as quick as it was.
        config()->set('killboard.rsi.timeout', 8);

        return Http::response(samplePicture());
    }]);
    $asked = fn (): int => array_count_values(askedOfRsi())[SAMPLE_FACE] ?? 0;

    RefreshPlayerProfile::dispatchSync($player);

    // Nothing is known about the picture, so the pilot keeps the one from before, and the address still waits.
    expect($player->refresh())->avatar->toBe(SAMPLE_FACE)->picture_hash->toBe(SAMPLE_COPY)->picture_source->toBe(OLD_FACE)
        ->and(sentToBucket())->toBe([])
        ->and($asked())->toBe(1);

    // Not again the next minute, and no process is started for it: after an hour, and after that once a day.
    foreach ([[20, 1, false], [41, 2, true], [120, 2, false], [1321, 3, true]] as [$minutesLater, $askedByThen, $due]) {
        $this->travel($minutesLater)->minutes();

        expect(catchUpTask()->filtersPass(app()))->toBe($due);
        $this->artisan('pictures:catch-up')->assertSuccessful();
        expect($asked())->toBe($askedByThen);
    }

    expect($player->refresh())->picture_hash->toBe(copyOf(samplePicture()))->picture_source->toBe(SAMPLE_FACE);
})->with([
    'forbidden' => [fn () => Http::response('', 403)],
    'unauthorized' => [fn () => Http::response('', 401)],
    'a request RSI does not understand' => [fn () => Http::response('', 400)],
    'a server error' => [fn () => Http::response('', 500)],
    'a bad gateway' => [fn () => Http::response('', 502)],
    'no connection' => [fn () => Http::failedConnection()],
    'a web page, by what RSI calls it' => [fn () => Http::response('Please wait', 200, ['Content-Type' => 'text/html; charset=UTF-8'])],
    'a web page, by what it begins with' => [fn () => Http::response("\n<!DOCTYPE html><html><body>Not available</body></html>")],
    // The status of a good answer, and no picture in it: that says nothing about the pilot either.
    'nothing' => [fn () => Http::response('')],
    'no content' => [fn () => Http::response('', 204)],
    'a line of text' => [fn () => Http::response('Access denied', 200, ['Content-Type' => 'text/plain'])],
    'a message in JSON' => [fn () => Http::response('{"error":"not available"}', 200, ['Content-Type' => 'application/json'])],
    'a message in XML' => [fn () => Http::response('<?xml version="1.0" encoding="UTF-8"?><Error><Code>AccessDenied</Code></Error>')],
    'far too many bytes that are no picture' => [fn () => Http::response(str_repeat('x', 2 * 1024 * 1024 + 1))],
    'half a picture' => [fn () => Http::response(substr(samplePicture(), 0, 500), 200, ['Content-Length' => '9000'])],
    // What Guzzle does when the body ends before the length it was announced with, or stalls.
    'a body that breaks off' => [fn () => Http::response(FnStream::decorate(Utils::streamFor('half'), ['read' => fn () => throw new RuntimeException('Response body ended early.')]))],
    'a picture that takes longer than a request may take' => [function () {
        config()->set('killboard.rsi.timeout', 0);

        return Http::response(FnStream::decorate(Utils::streamFor(''), ['eof' => fn (): bool => false, 'read' => fn (): string => str_repeat('x', 1024)]));
    }],
    'sent on to something that is no address' => [fn () => Http::response('', 302, ['Location' => 'https://:80'])],
    'sent on to a host that is not asked' => [fn () => Http::response('', 302, ['Location' => 'https://www.robertsspaceindustries.com/media/def456/heap_infobox/Face.jpg'])],
    'sent on to an address that is not encrypted' => [fn () => Http::response('', 301, ['Location' => 'http://robertsspaceindustries.com/media/def456/heap_infobox/Face.jpg'])],
    'sent on to itself' => [fn () => Http::response('', 302, ['Location' => SAMPLE_FACE])],
    'sent on without a word where to' => [fn () => Http::response('', 302)],
    'several choices and no word where they are' => [fn () => Http::response('', 300)],
    'not modified, though nobody asked whether it was' => [fn () => Http::response('', 304)],
]);

it('leaves one picture that RSI refuses alone, and goes on with the others and with everything else', function (): void {
    Exceptions::fake();
    $refused = Player::factory()->create(['avatar' => 'https://robertsspaceindustries.com/media/refused/heap_infobox/Face.jpg']);
    Player::factory()->count(5)->sequence(fn ($sequence): array => ['avatar' => "https://robertsspaceindustries.com/media/{$sequence->index}/heap_infobox/Face.jpg"])->create();
    fakeRsiAndBucket(['robertsspaceindustries.com/media/refused/*' => Http::response('', 403)]);

    foreach (range(1, 4) as $run) {
        $this->artisan('pictures:catch-up')->assertSuccessful();
        $this->travel(1)->minutes();
    }

    // The refusal was about that picture: nobody takes a break, and nothing is in the log.
    expect(Player::query()->whereNotNull('picture_hash')->count())->toBe(5)
        ->and($refused->refresh())->picture_hash->toBeNull()->picture_source->toBeNull()
        ->and(array_count_values(askedOfRsi())[$refused->avatar])->toBe(1)
        ->and(app(Pace::class)->pausedFor(Pace::PICTURES))->toBe(0)
        ->and(app(Pace::class)->pausedFor(Pace::PROFILES))->toBe(0)
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse();

    $this->actingAs(User::factory()->create(['rsi_code' => 'ABCDEFGHJK']))->post('/verify', ['pilot' => 'Test-Maru'])
        ->assertSessionHas('error', 'verify.code_missing');

    Exceptions::assertNothingReported();
});

it('asks for no picture for a while when RSI refuses several in a row, tells the owner, and goes on with everything else', function (): void {
    Exceptions::fake();
    Player::factory()->count(8)->sequence(fn ($sequence): array => ['avatar' => "https://robertsspaceindustries.com/media/{$sequence->index}/heap_infobox/Face.jpg"])->create();
    $withCopy = pilotWithCopy(['avatar' => SAMPLE_FACE, 'profile_checked_at' => now()]);
    $refuses = true;
    fakeRsiAndBucket(['robertsspaceindustries.com/media/*' => function () use (&$refuses) {
        return $refuses ? Http::response('', 403) : Http::response(samplePicture());
    }]);
    $breaks = fn (): int => collect(Exceptions::reported())->filter(fn (Throwable $exception): bool => str_contains($exception->getMessage(), 'RSI refuses the site its pictures (status 403'))->count();

    // A run ends with its first refusal, so this is one request a minute. The third different picture starts the break.
    foreach (range(1, 5) as $run) {
        $this->artisan('pictures:catch-up')->assertSuccessful();
        $this->travel(1)->minutes();
    }

    // A quarter of an hour, for pictures alone: profile pages, the status page and the ship list are asked as before.
    expect(askedOfRsi())->toHaveCount(3)
        ->and(app(Pace::class)->pausedFor(Pace::PICTURES))->toBe(720)
        ->and(app(Pace::class)->pausedFor(Pace::PROFILES))->toBe(0)
        ->and(app(Pace::class)->pausedFor())->toBe(0)
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse()
        ->and(Player::query()->whereNotNull('picture_source')->pluck('name')->all())->toBe(['Sample_Vex'])
        ->and($withCopy->refresh()->picture_hash)->toBe(SAMPLE_COPY)
        ->and(sentToBucket())->toBe([])
        ->and($breaks())->toBe(1);

    $this->actingAs(User::factory()->create(['rsi_code' => 'ABCDEFGHJK']))->post('/verify', ['pilot' => 'Test-Maru'])
        ->assertSessionHas('error', 'verify.code_missing');

    // After the break one picture is asked for. It is refused as well, so the next break is an hour.
    $this->travel(12)->minutes();
    expect(catchUpTask()->filtersPass(app()))->toBeTrue();
    $this->artisan('pictures:catch-up')->assertSuccessful();
    $this->travel(1)->minutes();
    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect(array_filter(askedOfRsi(), fn (string $address): bool => str_contains($address, '/media/')))->toHaveCount(4)
        ->and(app(Pace::class)->pausedFor(Pace::PICTURES))->toBe(3540)
        ->and($breaks())->toBe(2);

    // Nobody was written off: when RSI answers again, every picture gets its copy, and the row of refusals is over.
    $refuses = false;
    $this->travel(60)->minutes();

    foreach (range(1, 4) as $run) {
        $this->artisan('pictures:catch-up')->assertSuccessful();
        $this->travel(1)->minutes();
    }

    expect(Player::query()->whereNull('picture_hash')->count())->toBe(0)
        ->and(Player::query()->whereColumn('avatar', 'picture_source')->count())->toBe(9)
        ->and(app(Pace::class)->pausedFor(Pace::PICTURES))->toBe(0)
        ->and($breaks())->toBe(2);

    // A picture that is refused after that is one refused picture again.
    $refuses = true;
    Player::factory()->create(['avatar' => 'https://robertsspaceindustries.com/media/later/heap_infobox/Face.jpg']);
    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect(app(Pace::class)->pausedFor(Pace::PICTURES))->toBe(0)
        ->and($breaks())->toBe(2);
});

it('leaves an address that keeps failing alone for longer every time, however late it is asked for again', function (): void {
    $player = pilotWithCopy(['avatar' => SAMPLE_FACE]);
    fakeRsiAndBucket([SAMPLE_FACE => Http::response('', 500), 'robertsspaceindustries.com/media/late/*' => Http::response('', 502)]);
    $asked = fn (): int => count(askedOfRsi());

    // An hour, a day, a week, and then a month at a time: a dozen requests a year for an address that is dead.
    foreach ([[0, 1], [61, 2], [24 * 60 + 1, 3], [6 * 24 * 60, 3], [24 * 60 + 1, 4], [29 * 24 * 60, 4], [24 * 60 + 1, 5], [29 * 24 * 60, 5], [24 * 60 + 1, 6]] as [$minutesLater, $askedByThen]) {
        $this->travel($minutesLater)->minutes();
        $this->artisan('pictures:catch-up')->assertSuccessful();

        expect($asked())->toBe($askedByThen);
    }

    expect($player->refresh())->picture_hash->toBe(SAMPLE_COPY)->picture_source->toBe(OLD_FACE);

    // Asked for again long after it was due, the next failure still counts as a later one: a day, not an hour again.
    $late = Player::factory()->create(['avatar' => 'https://robertsspaceindustries.com/media/late/heap_infobox/Face.jpg']);
    $askedForLate = fn (): int => array_count_values(askedOfRsi())[$late->avatar] ?? 0;

    foreach ([[0, 1], [5 * 60, 2], [2 * 60, 2]] as [$minutesLater, $askedByThen]) {
        $this->travel($minutesLater)->minutes();
        $this->artisan('pictures:catch-up')->assertSuccessful();

        expect($askedForLate())->toBe($askedByThen);
    }
});

it('gives no picture and no organization back to a pilot who is taken off the board in the meantime', function (string $while): void {
    $player = Player::factory()->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    $remove = fn () => app(Moderation::class)->anonymize(Player::query()->findOrFail($player->id));
    fakeRsiAndBucket([
        'robertsspaceindustries.com/en/citizens/*' => function () use ($while, $remove) {
            $while === 'profile' && $remove();

            return Http::response(rsiProfilePage(organization: VISIBLE_ORGANIZATION));
        },
        SAMPLE_FACE => function () use ($while, $remove) {
            $while === 'picture' && $remove();

            return Http::response(samplePicture());
        },
    ]);

    RefreshPlayerProfile::dispatchSync($player);

    // At once, not when the scheduled task comes by. A copy that was made before the pilot was found to be gone
    // is deleted again.
    $copy = 'pilots/'.copyOf(samplePicture()).'.webp';

    expect($player->refresh())->name->toBe("Removed_Pilot_{$player->id}")->picture_hash->toBeNull()->picture_source->toBeNull()
        ->and($this->get("/players/Removed_Pilot_{$player->id}")->inertiaProps('pilot.avatar'))->toBeNull()
        ->and(array_values(array_filter(sentToBucket(), fn (string $sent): bool => str_contains($sent, 'pilots/'))))->toBe($while === 'picture' ? ["PUT {$copy}", "DELETE {$copy}"] : []);

    if ($while === 'profile') {
        expect($player)->avatar->toBeNull()->organization_id->toBeNull()
            ->and(askedOfRsi())->toBe(['https://robertsspaceindustries.com/en/citizens/Sample_Vex']);
    }
})->with(['profile', 'picture']);

it('deletes the old file only when the rankings have let go of it, and the file of a removed pilot at once', function (): void {
    config()->set('queue.default', 'database');
    $player = pilotWithCopy();
    fakeRsiAndBucket([SAMPLE_FACE => Http::response($face = samplePicture())]);
    $work = fn () => $this->artisan('queue:work', ['--once' => true, '--queue' => 'default,profiles']);
    $new = 'pilots/'.copyOf($face).'.webp';

    RefreshPlayerProfile::dispatchSync($player);

    // The rankings are kept for up to ten minutes and still name the old file.
    $this->travel(10)->minutes();
    $work();

    expect(sentToBucket())->toBe(["PUT {$new}"]);

    $this->travel(6)->minutes();
    $work();

    expect(sentToBucket())->toBe(["PUT {$new}", 'DELETE pilots/'.SAMPLE_COPY.'.webp']);

    $this->artisan('pilots:remove', ['name' => 'Sample_Vex', '--force' => true])->assertSuccessful();
    $work();

    expect(sentToBucket())->toBe(["PUT {$new}", 'DELETE pilots/'.SAMPLE_COPY.'.webp', "DELETE {$new}"]);
});

it('asks only RSI\'s own hosts for a picture, and only over https', function (string $address): void {
    Exceptions::fake();
    $player = pilotWithCopy(['avatar' => $address]);
    Http::fake(['*' => Http::response(samplePicture())]);

    // No process is started for an address that is never asked, and a run by hand asks nothing either.
    expect(catchUpTask()->filtersPass(app()))->toBeFalse();
    $this->artisan('pictures:catch-up')->assertSuccessful();
    $this->travel(2)->days();
    $this->artisan('pictures:catch-up')->assertSuccessful();

    Http::assertNothingSent();

    // Nothing is known about the picture, so the row keeps what it has and stays open. The owner is told once a day.
    expect($player->refresh())->picture_hash->toBe(SAMPLE_COPY)->picture_source->toBe(OLD_FACE);
    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(fn (RsiUnreachable $exception): bool => str_contains($exception->getMessage(), 'killboard.pictures.hosts'));
})->with([
    'http://robertsspaceindustries.com/media/a.jpg',
    'https://evil.example/media/a.jpg',
    'https://robertsspaceindustries.com.evil.example/a.jpg',
    'https://robertsspaceindustries.com@evil.example/a.jpg',
    'https://robertsspaceindustries.com:8443/a.jpg',
    'https://status.robertsspaceindustries.com/a.jpg',
    'https://169.254.169.254/latest/meta-data/',
    'file:///etc/passwd',
    'not an address',
]);

it('copies pictures and emblems from each of the hosts RSI keeps them on', function (string $address): void {
    $player = pilotWithCopy();
    $picture = samplePicture(red: 120);
    fakeRsiAndBucket([
        'robertsspaceindustries.com/en/citizens/*' => Http::response(rsiProfilePage(
            avatar: $address,
            organization: str_replace('/media/abc123/heap_infobox/Test-Logo.png', $address, VISIBLE_ORGANIZATION),
        )),
        // Asked twice, for the pilot and for the organization, and an answer can be read only once.
        $address => fn () => Http::response($picture),
    ]);

    RefreshPlayerProfile::dispatchSync($player);

    expect($player->refresh())->picture_hash->toBe(copyOf($picture))->picture_source->toBe($address)
        ->and($player->organization)->picture_hash->toBe(copyOf($picture))->picture_source->toBe($address);
})->with([
    'https://robertsspaceindustries.com/media/new222/heap_infobox/New.jpg',
    'https://cdn.robertsspaceindustries.com/new222/heap_infobox.jpg',
    'https://media.robertsspaceindustries.com/new222/heap_infobox.png',
    'https://theverse.robertsspaceindustries.com/new222/heap_infobox.jfif',
]);

it('keeps the copy when the profile names a picture on a host that is not asked, and fetches it once the host is added', function (): void {
    Exceptions::fake();
    $player = pilotWithCopy();
    $elsewhere = 'https://images.robertsspaceindustries.com/media/new222/heap_infobox/New.jpg';
    fakeRsiAndBucket([
        'robertsspaceindustries.com/en/citizens/*' => Http::response(rsiProfilePage(avatar: $elsewhere)),
        $elsewhere => Http::response($face = samplePicture(red: 120)),
    ]);

    RefreshPlayerProfile::dispatchSync($player);
    $this->artisan('pictures:catch-up')->assertSuccessful();

    // RSI may have moved its pictures: that says nothing about the pilot, and the log names the host.
    expect($player->refresh())->avatar->toBe($elsewhere)->picture_hash->toBe(SAMPLE_COPY)->picture_source->toBe(OLD_FACE)
        ->and(askedOfRsi())->toBe(['https://robertsspaceindustries.com/en/citizens/Sample_Vex'])
        ->and(sentToBucket())->toBe([])
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse();

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RsiUnreachable $exception): bool => str_contains($exception->getMessage(), 'A picture is at https://images.robertsspaceindustries.com,'));

    config()->set('killboard.pictures.hosts', [...config('killboard.pictures.hosts'), 'images.robertsspaceindustries.com']);

    expect(catchUpTask()->filtersPass(app()))->toBeTrue();
    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect($player->refresh())->picture_hash->toBe(copyOf($face))->picture_source->toBe($elsewhere)
        ->and(sentToBucket())->toBe(['PUT pilots/'.copyOf($face).'.webp', 'DELETE pilots/'.SAMPLE_COPY.'.webp']);
});

it('follows a redirect to RSI\'s own hosts and to no others, three times at most, and keeps the copy it has otherwise', function (string $target, bool $copied, int $asked): void {
    Exceptions::fake();
    $player = pilotWithCopy(['avatar' => SAMPLE_FACE]);
    $sendsOnTo = fn (string $address) => Http::response('', 302, ['Location' => $address]);
    Http::fake([
        SAMPLE_FACE => $sendsOnTo($target),
        SAMPLE_BUCKET.'/*' => Http::response(),
        'https://cdn.robertsspaceindustries.com/moved.jpg' => Http::response(samplePicture()),
        'https://robertsspaceindustries.com/moved.jpg' => Http::response(samplePicture()),
        'https://robertsspaceindustries.com/first.jpg' => $sendsOnTo('/second.jpg'),
        'https://robertsspaceindustries.com/second.jpg' => $sendsOnTo('/third.jpg'),
        'https://robertsspaceindustries.com/third.jpg' => $sendsOnTo('/moved.jpg'),
    ]);

    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect($player->refresh())
        ->picture_hash->toBe($copied ? copyOf(samplePicture()) : SAMPLE_COPY)
        ->picture_source->toBe($copied ? SAMPLE_FACE : OLD_FACE)
        ->and(askedOfRsi())->toHaveCount($asked)
        ->and(sentToBucket())->toBe($copied ? ['PUT pilots/'.copyOf(samplePicture()).'.webp', 'DELETE pilots/'.SAMPLE_COPY.'.webp'] : []);
})->with([
    'to another of its hosts' => ['https://cdn.robertsspaceindustries.com/moved.jpg', true, 2],
    'on the same host' => ['/moved.jpg', true, 2],
    'three times' => ['/second.jpg', true, 4],
    'four times' => ['/first.jpg', false, 4],
    'to this server' => ['http://127.0.0.1/secret', false, 1],
    'to another site' => ['https://evil.example/a.jpg', false, 1],
    'in a circle' => [SAMPLE_FACE, false, 1],
]);

it('deletes the copy of a pilot who is taken off the board, unless another pilot shows the same picture', function (bool $shared): void {
    $player = pilotWithCopy();
    Player::factory()->create(['picture_hash' => $shared ? SAMPLE_COPY : null]);
    fakeRsiAndBucket();

    $this->artisan('pilots:remove', ['name' => 'Sample_Vex', '--force' => true])->assertSuccessful();

    expect($player->refresh())->avatar->toBeNull()->picture_hash->toBeNull()->picture_source->toBeNull()
        ->and(sentToBucket())->toBe($shared ? [] : ['DELETE pilots/'.SAMPLE_COPY.'.webp'])
        ->and(askedOfRsi())->toBe([]);
})->with(['nobody else shows it' => false, 'another pilot shows it too' => true]);

it('asks the bucket again later when it did not delete a copy', function (): void {
    Http::fake([SAMPLE_BUCKET.'/*' => Http::response('', 503)]);

    expect(fn () => DiscardPicture::dispatchSync(Pictures::PILOTS, SAMPLE_COPY))->toThrow(RequestException::class);
});

it('lets go of the emblem of an organization that no pilot on the board belongs to any more', function (): void {
    $left = Organization::factory()->create(['icon' => SAMPLE_EMBLEM, 'picture_source' => SAMPLE_EMBLEM, 'picture_hash' => SAMPLE_COPY]);
    $stays = Organization::factory()->create(['icon' => OLD_FACE, 'picture_source' => OLD_FACE, 'picture_hash' => str_repeat('b', 32)]);
    $member = Player::factory()->for($left)->create();
    Player::factory()->for($stays)->create();
    fakeRsiAndBucket();

    expect(catchUpTask()->filtersPass(app()))->toBeFalse();

    app(Moderation::class)->anonymize($member);

    expect(catchUpTask()->filtersPass(app()))->toBeTrue();
    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect($left->refresh())->icon->toBeNull()->picture_hash->toBeNull()->picture_source->toBeNull()
        ->and($stays->refresh()->picture_hash)->toBe(str_repeat('b', 32))
        ->and(sentToBucket())->toBe(['DELETE organizations/'.SAMPLE_COPY.'.webp'])
        ->and(askedOfRsi())->toBe([])
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse();
});

it('shows pictures from its own bucket and from nowhere else', function (): void {
    $organization = Organization::factory()->create(['spectrum_id' => 'TESTORG', 'icon' => SAMPLE_EMBLEM]);
    $player = Player::factory()->for($organization)->create(['name' => 'Sample_Vex', 'avatar' => SAMPLE_FACE]);
    Kill::factory()->create(['killer_id' => $player->id]);

    // Addresses on RSI from before the site made copies never reach a browser.
    expect($this->get('/players/Sample_Vex')->inertiaProps('pilot'))->avatar->toBeNull()->organization->icon->toBeNull()
        ->and($this->get('/organizations/TESTORG')->inertiaProps('organization.icon'))->toBeNull()
        ->and($this->get('/kills')->inertiaProps('feed.data.0.killer.avatar'))->toBeNull();

    $player->update(['picture_hash' => SAMPLE_COPY]);
    $organization->update(['picture_hash' => str_repeat('b', 32)]);
    $this->travel(1)->minutes();

    expect($this->get('/players/Sample_Vex')->inertiaProps('pilot'))
        ->avatar->toBe('https://img.sc-killboard.com/pilots/'.SAMPLE_COPY.'.webp')
        ->organization->icon->toBe('https://img.sc-killboard.com/organizations/'.str_repeat('b', 32).'.webp')
        ->and($this->get('/kills')->inertiaProps('feed.data.0.killer.avatar'))->toBe('https://img.sc-killboard.com/pilots/'.SAMPLE_COPY.'.webp');

    // A preview that keeps its pictures elsewhere shows them from there.
    config()->set('killboard.pictures.url', 'https://pictures.example.com/preview/');

    expect($this->get('/organizations/TESTORG')->inertiaProps('organization.icon'))->toBe('https://pictures.example.com/preview/organizations/'.str_repeat('b', 32).'.webp');
});

it('shows a new picture on the pilot\'s page at once', function (): void {
    $player = Player::factory()->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    Kill::factory()->create(['killer_id' => $player->id]);
    fakeRsiAndBucket();

    expect($this->get('/players/Sample_Vex')->inertiaProps('feed.data.0.killer.avatar'))->toBeNull();

    RefreshPlayerProfile::dispatchSync($player);

    expect($this->get('/players/Sample_Vex')->inertiaProps('feed.data.0.killer.avatar'))->toBe('https://img.sc-killboard.com/pilots/'.copyOf(samplePicture()).'.webp');
});

it('lets browsers load pictures from its own bucket and from Discord, and no longer from RSI', function (): void {
    expect($this->get('/legal')->headers->get('Content-Security-Policy'))
        ->toContain("img-src 'self' data: https://img.sc-killboard.com https://cdn.discordapp.com;")
        ->not->toContain('robertsspaceindustries');

    config()->set('killboard.pictures.url', 'http://127.0.0.1:8864/preview-pictures/');
    expect(SecurityHeaders::contentSecurityPolicy())->toContain("img-src 'self' data: http://127.0.0.1:8864 https://cdn.discordapp.com;");

    // A setting that is no address adds nothing to the policy, and above all no rule of its own.
    config()->set('killboard.pictures.url', 'https://img.example.com; script-src https://evil.example');
    expect(SecurityHeaders::contentSecurityPolicy())->toContain("img-src 'self' data: https://cdn.discordapp.com;")->not->toContain('evil.example');
});

it('makes no copy and asks nobody for a picture while the bucket is not set up', function (string $missing): void {
    config()->set("services.pictures.{$missing}", null);
    $new = Player::factory()->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    $removed = pilotWithCopy(['name' => 'Test-Maru']);
    Http::fake(['robertsspaceindustries.com/en/citizens/*' => Http::response(rsiProfilePage(organization: VISIBLE_ORGANIZATION))]);

    RefreshPlayerProfile::dispatchSync($new);
    app(Moderation::class)->anonymize($removed);
    $this->artisan('pictures:catch-up')->assertSuccessful();

    // The profile is read as before, and the address waits for the day the bucket is there.
    expect($new->refresh())->avatar->toBe(SAMPLE_FACE)->organization_id->not->toBeNull()->picture_hash->toBeNull()
        ->and($this->get('/players/Sample_Vex')->inertiaProps('pilot.avatar'))->toBeNull()
        ->and(askedOfRsi())->toBe(['https://robertsspaceindustries.com/en/citizens/Sample_Vex'])
        ->and(sentToBucket())->toBe([])
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse();
})->with(['endpoint', 'key', 'secret']);

it('makes no copy and asks nobody for a picture while the endpoint of the bucket is misspelled, and says what is wrong', function (string $endpoint): void {
    Exceptions::fake();
    config()->set('services.pictures.endpoint', $endpoint);
    $new = Player::factory()->create(['name' => 'Sample_Vex', 'profile_checked_at' => null]);
    Player::factory()->create(['avatar' => OLD_FACE]);
    Http::fake(['robertsspaceindustries.com/en/citizens/*' => Http::response(rsiProfilePage())]);

    RefreshPlayerProfile::dispatchSync($new);

    // The scheduled task does not start, minute after minute, and the log says why once a day.
    expect(catchUpTask()->filtersPass(app()))->toBeFalse()
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse();
    $this->artisan('pictures:catch-up')->expectsOutputToContain('PICTURES_ENDPOINT has to be the address of the Cloudflare account and nothing else')->assertFailed();

    // No picture was downloaded from RSI to be sent nowhere, or to a name no page looks for.
    expect(askedOfRsi())->toBe(['https://robertsspaceindustries.com/en/citizens/Sample_Vex'])
        ->and($new->refresh())->avatar->toBe(SAMPLE_FACE)->picture_hash->toBeNull()->picture_source->toBeNull();

    Http::assertSentCount(1);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (Exception $exception): bool => $exception->getMessage() === PictureStore::MISSPELLED);
})->with([
    'without https://' => 'account.r2.example.com',
    'with the name of the bucket after it' => 'https://account.r2.example.com/sc-killboard-pictures',
    'not encrypted' => 'http://account.r2.example.com',
    'with a question after it' => 'https://account.r2.example.com?bucket=sc-killboard-pictures',
]);

it('takes the endpoint of the bucket with a slash at its end', function (): void {
    config()->set('services.pictures.endpoint', 'https://r2.example.com/');
    $player = Player::factory()->create(['avatar' => SAMPLE_FACE]);
    fakeRsiAndBucket();

    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect(sentToBucket())->toBe(['PUT pilots/'.copyOf(samplePicture()).'.webp'])
        ->and($player->refresh()->picture_hash)->toBe(copyOf(samplePicture()));
});

it('copies the pictures from before, a few every minute and without looking up a profile', function (): void {
    config()->set('killboard.pictures.catch_up_per_minute', 2);
    $organization = Organization::factory()->create(['icon' => SAMPLE_EMBLEM]);
    Player::factory()->for($organization)->count(4)->sequence(fn ($sequence): array => ['avatar' => "https://robertsspaceindustries.com/media/{$sequence->index}/heap_infobox/Face.jpg"])->create();
    // No pilot belongs to this one any more, so its emblem is not asked for.
    $empty = Organization::factory()->create(['icon' => OLD_FACE]);
    fakeRsiAndBucket();
    $copies = fn (): int => Player::query()->whereNotNull('picture_hash')->count() + Organization::query()->whereNotNull('picture_hash')->count();

    expect(catchUpTask())->expression->toBe('* * * * *')->onOneServer->toBeTrue()->withoutOverlapping->toBeTrue()
        ->and(catchUpTask()->filtersPass(app()))->toBeTrue();

    foreach ([2, 4, 5] as $minute => $expected) {
        $this->travel($minute)->minutes();
        $this->artisan('pictures:catch-up')->assertSuccessful();

        expect($copies())->toBe($expected);
    }

    expect(askedOfRsi())->toHaveCount(5)->each->toContain('/media/')
        ->and($empty->refresh())->icon->toBeNull()->picture_hash->toBeNull()
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse();
});

it('asks for no emblem from before that RSI lends to every organization without one', function (): void {
    $organization = Organization::factory()->create(['icon' => 'https://robertsspaceindustries.com/rsi/static/images/organization/defaults/thumbnail/generic.png']);
    Player::factory()->for($organization)->create();
    Http::fake(['*' => Http::response(samplePicture())]);

    $this->artisan('pictures:catch-up')->assertSuccessful();

    Http::assertNothingSent();
    expect($organization->refresh())->picture_hash->toBeNull()->picture_source->toBe($organization->icon)
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse();
});

it('leaves RSI alone for an hour when the bucket does not take a copy', function (Closure $firstAnswer): void {
    Exceptions::fake();
    $players = Player::factory()->count(2)->sequence(fn ($sequence): array => ['avatar' => "https://robertsspaceindustries.com/media/{$sequence->index}/heap_infobox/Face.jpg"])->create();
    $answers = 0;
    fakeRsiAndBucket([SAMPLE_BUCKET.'/*' => function () use ($firstAnswer, &$answers) {
        return $answers++ === 0 ? $firstAnswer() : Http::response();
    }]);

    $this->artisan('pictures:catch-up')->assertSuccessful();
    $this->travel(30)->minutes();
    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect(askedOfRsi())->toHaveCount(1)
        ->and(catchUpTask()->filtersPass(app()))->toBeFalse()
        ->and(Player::query()->whereNotNull('picture_hash')->count())->toBe(0);

    $this->travel(31)->minutes();
    $this->artisan('pictures:catch-up')->assertSuccessful();

    expect(Player::query()->whereNotNull('picture_hash')->count())->toBe(2)
        ->and($players[0]->refresh()->picture_source)->toBe($players[0]->avatar);

    Exceptions::assertReportedCount(1);
})->with([
    'it refuses the copy' => [fn () => Http::response('', 403)],
    'it does not answer' => [fn () => Http::failedConnection()],
    // Anything else that goes wrong on the way there costs RSI a download just the same.
    'the request cannot be made at all' => [fn () => throw new ErrorException('A made-up error on the way to the bucket.')],
]);

it('turns a picture the way its camera says to, as a browser does on RSI\'s page', function (int $orientation, string $byteOrder, array $shown): void {
    $copy = imagecreatefromstring((string) app(PictureMaker::class)->make(turnedPicture($orientation, $byteOrder)));
    $colourAt = function (int $x, int $y) use ($copy): string {
        ['red' => $red, 'green' => $green, 'blue' => $blue] = imagecolorsforindex($copy, (int) imagecolorat($copy, $x, $y));

        return match (true) {
            $red > 150 && $green > 150 && $blue > 150 => 'white',
            $red > 150 => 'red',
            $green > 150 => 'green',
            default => 'blue',
        };
    };

    // The middle square of 240 by 160 pixels, whichever way it is turned. Its corners, clockwise from the upper left.
    expect([imagesx($copy), imagesy($copy)])->toBe([160, 160])
        ->and([$colourAt(40, 40), $colourAt(120, 40), $colourAt(120, 120), $colourAt(40, 120)])->toBe($shown);
})->with([
    'as it is stored' => [1, 'MM', ['red', 'green', 'white', 'blue']],
    'mirrored' => [2, 'MM', ['green', 'red', 'blue', 'white']],
    'upside down' => [3, 'MM', ['white', 'blue', 'red', 'green']],
    'upside down and mirrored' => [4, 'MM', ['blue', 'white', 'green', 'red']],
    'on its left side and mirrored' => [5, 'MM', ['red', 'blue', 'white', 'green']],
    'on its left side, as a phone held upright stores it' => [6, 'MM', ['blue', 'red', 'green', 'white']],
    'on its right side and mirrored' => [7, 'MM', ['white', 'green', 'red', 'blue']],
    'on its right side' => [8, 'MM', ['green', 'white', 'blue', 'red']],
    'on its left side, in the byte order of the other makers' => [6, 'II', ['blue', 'red', 'green', 'white']],
    'a number that means nothing' => [9, 'MM', ['red', 'green', 'white', 'blue']],
]);

it('copies a picture as it is stored when the note of its camera cannot be read', function (string $notes): void {
    $picture = turnedPicture(6, 'MM');
    // The picture with other notes in the place of its own, and with a length that the notes do not have.
    $broken = substr($picture, 0, 2)."\xFF\xE1".pack('n', strlen($notes) + 2).$notes.substr($picture, 2 + 4 + unpack('n', $picture, 4)[1] - 2);

    expect(copyOf($broken))->toBe(copyOf(turnedPicture(1, 'MM')));
})->with([
    'no notes' => [''],
    'notes that break off' => ["Exif\0\0MM\0\x2A\0\0\0\x08\0\x01\x01\x12"],
    'a list that begins past the end' => ["Exif\0\0MM\0\x2A\xFF\xFF\xFF\xF0\0\x01"],
    'a list that claims more notes than it has' => ["Exif\0\0II\x2A\0\x08\0\0\0\xFF\xFF"],
    'no order of bytes' => ["Exif\0\0XX\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0"],
]);
