<?php

use App\Jobs\RefreshPlayerProfile;
use App\Models\Player;
use App\Models\User;
use App\Services\Pictures\Pictures;
use App\Services\Rsi\Pace;
use App\Services\Rsi\RsiUnreachable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

/*
| RSI is asked at a pace, by all machines and queue workers together, and not at all for as long as it asks for a
| break. A look-up that has to wait goes back to the queue: nothing is lost, and waiting is no failure.
*/

beforeEach(function (): void {
    $this->withoutVite();
    // The pace counts by the minute of the clock, and this is the first second of one.
    $this->travelTo(now()->startOfMinute());
    setUpPictureBucket();
});

/**
 * Hands the look-up of a pilot to a queue worker and says what it did with it: the job, to ask it how it ended.
 */
function lookUp(Player $player): RefreshPlayerProfile
{
    $job = (new RefreshPlayerProfile($player))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

/**
 * What a queue worker of the live site does with the next job (docker/supervisord.conf).
 */
function workOnce(): void
{
    test()->artisan('queue:work', ['--once' => true, '--queue' => 'default,profiles', '--tries' => 3]);
}

/**
 * @return list<Player> pilots whose profiles were never looked up
 */
function unknownPilots(string ...$names): array
{
    return array_map(fn (string $name): Player => Player::factory()->create(['name' => $name, 'profile_checked_at' => null]), $names);
}

it('asks RSI for no more than a few things a minute, whoever asks', function (): void {
    config()->set('killboard.rsi.requests_per_minute', 3);
    [$vex, $maru, $orrin] = unknownPilots('Sample_Vex', 'Test-Maru', 'Example_Orrin');
    fakeRsiAndBucket();

    // A profile and its picture, then a profile whose picture has no turn left, then nothing at all.
    lookUp($vex)->assertNotReleased();
    lookUp($maru)->assertNotReleased();
    lookUp($orrin)->assertReleased(delay: 60)->assertNotFailed();
    $this->artisan('pictures:catch-up');

    expect(askedOfRsi())->toHaveCount(3)
        ->and($vex->refresh()->picture_hash)->not->toBeNull()
        ->and($maru->refresh())->picture_hash->toBeNull()->profile_checked_at->not->toBeNull()
        ->and($orrin->refresh()->profile_checked_at)->toBeNull();

    $this->travel(61)->seconds();
    $this->artisan('pictures:catch-up');
    lookUp($orrin)->assertNotReleased();

    // The picture that had to wait is copied without a second look at the profile.
    expect($maru->refresh()->picture_hash)->not->toBeNull()
        ->and($orrin->refresh()->picture_hash)->not->toBeNull()
        ->and(askedOfRsi())->toHaveCount(6)
        ->and(array_count_values(array_filter(askedOfRsi(), fn (string $address): bool => str_contains($address, '/citizens/'))))->toHaveCount(3)->each->toBe(1);
});

it('asks RSI nothing for as long as it says after it answered that it has too much to do', function (Closure $answer, int $seconds): void {
    Exceptions::fake();
    [$vex, $maru] = unknownPilots('Sample_Vex', 'Test-Maru');
    $waiting = Player::factory()->create(['avatar' => SAMPLE_FACE]);
    fakeRsiAndBucket(['robertsspaceindustries.com/en/citizens/Sample_Vex' => fn () => $answer()]);

    // Back to the queue, an hour at most: the job looks again then.
    lookUp($vex)->assertReleased(delay: min(3600, $seconds))->assertNotFailed();

    expect(app(Pace::class)->pausedFor())->toBe($seconds)
        ->and($vex->refresh()->profile_checked_at)->toBeNull();

    // Everybody else waits as well: another look-up, the pictures that wait for their copy, a person who verifies.
    // The scheduled task does not even start for the pictures.
    $this->travel($seconds - 60)->seconds();
    lookUp($maru)->assertReleased(delay: 60)->assertNotFailed();
    expect(app(Pictures::class)->hasWork())->toBeFalse();
    $this->artisan('pictures:catch-up');
    $this->actingAs(User::factory()->create(['rsi_code' => 'ABCDEFGHJK']))->post('/verify', ['pilot' => 'Test-Maru'])
        ->assertSessionHas('error', 'verify.unreachable');

    expect(askedOfRsi())->toBe(['https://robertsspaceindustries.com/en/citizens/Sample_Vex']);

    // That a break is on is no news: the person who was sent away is not one more line in the log.
    Exceptions::assertNothingReported();

    $this->travel(61)->seconds();
    lookUp($maru)->assertNotReleased();
    expect(app(Pictures::class)->hasWork())->toBeTrue();
    $this->artisan('pictures:catch-up');

    expect($maru->refresh()->picture_hash)->not->toBeNull()
        ->and($waiting->refresh()->picture_hash)->not->toBeNull();
})->with([
    'too many requests, for an hour' => [fn () => Http::response('', 429, ['Retry-After' => '3600']), 3600],
    'too many requests, and no word for how long' => [fn () => Http::response('', 429), 900],
    'service unavailable, for a minute: a quarter of an hour at least' => [fn () => Http::response('', 503, ['Retry-After' => '60']), 900],
    'service unavailable, until a time of day' => [fn () => Http::response('', 503, ['Retry-After' => now()->addHours(2)->toRfc7231String()]), 7200],
    'too many requests, for a year: a day at most' => [fn () => Http::response('', 429, ['Retry-After' => '31536000']), 86400],
]);

it('takes the same break when RSI says so about a picture', function (): void {
    $waiting = Player::factory()->create(['avatar' => SAMPLE_FACE]);
    [$vex] = unknownPilots('Sample_Vex');
    fakeRsiAndBucket([SAMPLE_FACE => Http::sequence()->push('', 429, ['Retry-After' => '1800'])->whenEmpty(fn () => Http::response(samplePicture()))]);

    $this->artisan('pictures:catch-up');
    lookUp($vex)->assertReleased(delay: 1800);

    expect(askedOfRsi())->toBe([SAMPLE_FACE])
        ->and($waiting->refresh())->picture_hash->toBeNull()->picture_source->toBeNull();

    $this->travel(1801)->seconds();
    $this->artisan('pictures:catch-up');

    expect($waiting->refresh()->picture_hash)->not->toBeNull();
});

it('empties a line of look-ups as fast as the pace allows, and without taking the whole line off the queue every minute', function (): void {
    config()->set('queue.default', 'database');
    config()->set('killboard.rsi.requests_per_minute', 4);
    $pilots = unknownPilots(...array_map(fn (int $number): string => "Sample_Pilot_{$number}", range(1, 24)));
    fakeRsiAndBucket();

    foreach ($pilots as $pilot) {
        RefreshPlayerProfile::dispatch($pilot);
    }

    $minutes = 0;
    $jobsTaken = 0;
    $mostInAMinute = 0;

    // A queue worker that takes every job that is due, and the scheduled task, minute after minute.
    while ($minutes < 60 && (DB::table('jobs')->exists() || Player::query()->whereNull('picture_hash')->exists())) {
        $askedBefore = count(askedOfRsi());

        while (DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->exists()) {
            workOnce();
            $jobsTaken++;
        }

        $this->artisan('pictures:catch-up');
        $mostInAMinute = max($mostInAMinute, count(askedOfRsi()) - $askedBefore);
        $this->travel(1)->minutes();
        $minutes++;
    }

    // 24 look-ups are 48 requests, a profile and a picture each: twelve minutes at four a minute, and not one more.
    // Sent back to come again a minute later each time, as it was, they were not done within the hour. Had the
    // whole line come back every minute, the worker would have taken 156 jobs off the queue to do these 24.
    expect($minutes)->toBe(12)
        ->and($jobsTaken)->toBeLessThan(110)
        ->and($mostInAMinute)->toBe(4)
        ->and(askedOfRsi())->toHaveCount(48)
        ->and(Player::query()->whereNotNull('picture_hash')->count())->toBe(24)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('counts by the minute of the clock, so that whoever comes back at the second they were told to has their turn', function (): void {
    // The cache of the live site, where a count and its end kept in two entries can come apart by a second.
    config()->set('cache.default', 'database');
    config()->set('killboard.rsi.requests_per_minute', 2);
    [$vex, $maru, $orrin, $quill] = unknownPilots('Sample_Vex', 'Test-Maru', 'Example_Orrin', 'Made_Up_Quill');
    fakeRsiAndBucket();
    $this->travel(37)->seconds();

    // A profile and its picture are this minute's two turns. The next two are told the end of the minute, which is
    // 23 seconds away, and the one after them the end of the next.
    lookUp($vex)->assertNotReleased();
    lookUp($maru)->assertReleased(delay: 23)->assertNotFailed();
    lookUp($orrin)->assertReleased(delay: 23)->assertNotFailed();
    lookUp($quill)->assertReleased(delay: 83)->assertNotFailed();

    $this->travel(23)->seconds();
    lookUp($maru)->assertNotReleased();
    lookUp($orrin)->assertReleased(delay: 60)->assertNotFailed();

    expect($maru->refresh())->profile_checked_at->not->toBeNull()->picture_hash->not->toBeNull()
        ->and(askedOfRsi())->toHaveCount(4);
});

it('asks for no profile for a while when RSI refuses several in a row, lets the look-ups wait, and goes on with everything else', function (): void {
    Exceptions::fake();
    config()->set('queue.default', 'database');
    $pilots = unknownPilots(...array_map(fn (int $number): string => "Sample_Pilot_{$number}", range(1, 12)));
    $refuses = true;
    fakeRsiAndBucket(['robertsspaceindustries.com/en/citizens/*' => function (Request $request) use (&$refuses) {
        return $refuses ? Http::response('', 403) : Http::response(rsiProfilePage(name: basename($request->url())));
    }]);
    $workFor = function (int $minutes): void {
        foreach (range(1, $minutes) as $minute) {
            while (DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->exists()) {
                workOnce();
            }

            $this->travel(1)->minutes();
        }
    };
    $reported = fn (string $what): int => collect(Exceptions::reported())->filter(fn (Throwable $exception): bool => str_contains($exception->getMessage(), $what))->count();
    $breaks = fn (): int => $reported('RSI refuses the site its profiles (status 403');

    foreach ($pilots as $pilot) {
        RefreshPlayerProfile::dispatch($pilot);
    }

    $workFor(23);

    // Three different pilots, then a quarter of an hour without a profile, then one more and an hour without. Asked
    // at the pace with three tries each, as it was, these were 36 requests, and every look-up ended as failed. Only
    // the first two count as look-ups that failed: the ones whose answer began a break wait like everybody else.
    expect(askedOfRsi())->toHaveCount(4)
        ->and(DB::table('jobs')->count())->toBe(12)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($breaks())->toBe(2)
        ->and($reported('RSI answered with status 403'))->toBe(2)
        ->and(app(Pace::class)->pausedFor(Pace::PROFILES))->toBe(3600 - 8 * 60)
        // Pictures, the status page and the ship list are not what RSI refused.
        ->and(app(Pace::class)->pausedFor(Pace::PICTURES))->toBe(0)
        ->and(app(Pace::class)->pausedFor())->toBe(0);

    // Somebody may be waiting to verify their pilot: while RSI goes on refusing, one profile is asked for every
    // hour, and the breaks grow no longer than that.
    $workFor(60);

    expect(askedOfRsi())->toHaveCount(5)
        ->and($breaks())->toBe(3)
        ->and($reported('RSI answered with status 403'))->toBe(2)
        ->and(app(Pace::class)->pausedFor(Pace::PROFILES))->toBe(3600 - 8 * 60);

    // A person is told that RSI is not answering, and RSI is not asked.
    $this->actingAs(User::factory()->create(['rsi_code' => 'ABCDEFGHJK']))->post('/verify', ['pilot' => 'Test-Maru'])
        ->assertSessionHas('error', 'verify.unreachable');

    expect(askedOfRsi())->toHaveCount(5);

    // RSI answers again: nobody was given up, and the row of refusals is over.
    $refuses = false;
    $workFor(60);

    expect(Player::query()->whereNull('profile_checked_at')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(app(Pace::class)->pausedFor(Pace::PROFILES))->toBe(0)
        ->and($breaks())->toBe(3);
});

it('takes one refused profile for what it is: a look-up that failed, and no reason for a break', function (): void {
    Exceptions::fake();
    [$vex, $maru, $orrin, $quill, $nobody] = unknownPilots('Sample_Vex', 'Test-Maru', 'Example_Orrin', 'Made_Up_Quill', 'Nobody_Here');
    fakeRsiAndBucket([
        'robertsspaceindustries.com/en/citizens/Sample_Vex' => Http::response('', 403),
        'robertsspaceindustries.com/en/citizens/Test-Maru' => Http::response('', 401),
        'robertsspaceindustries.com/en/citizens/Made_Up_Quill' => Http::response('', 403),
        'robertsspaceindustries.com/en/citizens/Nobody_Here' => Http::response('', 404),
    ]);
    $isRefused = fn (Player $pilot) => expect(fn () => lookUp($pilot))->toThrow(RsiUnreachable::class, 'RSI answered with status 40');

    // The same pilot again and again is one refusal, and two pilots are no row of three.
    array_map($isRefused, [$vex, $vex, $vex, $maru]);

    // An answer ends the row, "there is no such pilot" too: the next pilot RSI refuses is the first one again.
    lookUp($nobody)->assertNotReleased();
    array_map($isRefused, [$quill, $vex]);

    $this->travel(1)->minutes();
    lookUp($orrin)->assertNotReleased();
    array_map($isRefused, [$maru, $quill]);

    expect(app(Pace::class)->pausedFor(Pace::PROFILES))->toBe(0)
        ->and($orrin->refresh()->profile_checked_at)->not->toBeNull();

    Exceptions::assertNothingReported();
});

it('waits longer after every break while RSI goes on refusing: up to a day for a picture, an hour for a profile', function (string $kind, array $breaks): void {
    Exceptions::fake();

    foreach (['first', 'second'] as $what) {
        app(Pace::class)->refused($kind, $what, 403);
    }

    expect(app(Pace::class)->pausedFor($kind))->toBe(0);

    foreach ($breaks as $seconds) {
        app(Pace::class)->refused($kind, 'third', 403);

        expect(app(Pace::class)->pausedFor($kind))->toBe($seconds);

        $this->travel($seconds)->seconds();
    }

    Exceptions::assertReportedCount(count($breaks));
})->with([
    'a picture' => [Pace::PICTURES, [900, 3600, 86400, 86400]],
    'a profile' => [Pace::PROFILES, [900, 3600, 3600, 3600]],
]);

it('starts one break and no second one when several refusals arrive at the same moment', function (): void {
    Exceptions::fake();

    // Four workers that each asked for another picture before the first of them had its answer.
    foreach (['first', 'second', 'third', 'fourth'] as $picture) {
        app(Pace::class)->refused(Pace::PICTURES, "https://robertsspaceindustries.com/media/{$picture}/heap_infobox/Face.jpg", 403);
    }

    expect(app(Pace::class)->pausedFor(Pace::PICTURES))->toBe(900);
    Exceptions::assertReportedCount(1);
});

it('counts a person who verifies a pilot in the pace, without making them wait for a turn', function (): void {
    config()->set('killboard.rsi.requests_per_minute', 2);
    [$vex] = unknownPilots('Sample_Vex');
    [$first, $second, $third] = User::factory()->count(3)->create(['rsi_code' => 'ABCDEFGHJK']);
    $verify = fn (User $user) => $this->actingAs($user)->post('/verify', ['pilot' => 'Test-Maru']);
    fakeRsiAndBucket();

    // Two people are let through at once, and their looks at the profile are what RSI is asked in this minute:
    // the background has no turn left.
    $verify($first)->assertSessionHas('error', 'verify.code_missing');
    $verify($second)->assertSessionHas('error', 'verify.code_missing');
    lookUp($vex)->assertReleased(delay: 60)->assertNotFailed();

    // More people than the whole pace: the next one is told to try again in a minute, and RSI is not asked.
    $verify($third)->assertSessionHas('error', 'verify.busy');

    expect(askedOfRsi())->toBe(array_fill(0, 2, 'https://robertsspaceindustries.com/en/citizens/Test-Maru'));

    $this->travel(61)->seconds();
    $verify($third)->assertSessionHas('error', 'verify.code_missing');
});

it('lets a look-up wait for its turn as often as it takes, and then does it', function (): void {
    config()->set('queue.default', 'database');
    config()->set('killboard.rsi.requests_per_minute', 0);
    [$vex] = unknownPilots('Sample_Vex');
    fakeRsiAndBucket();

    RefreshPlayerProfile::dispatch($vex);

    // More often than the worker tries a job that fails.
    foreach (range(1, 5) as $turn) {
        workOnce();
        $this->travel(2)->hours();
    }

    expect(DB::table('jobs')->pluck('attempts')->all())->toBe([5])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(askedOfRsi())->toBe([]);

    config()->set('killboard.rsi.requests_per_minute', 10);
    workOnce();

    expect($vex->refresh())->profile_checked_at->not->toBeNull()->picture_hash->not->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('tries a look-up that fails again for hours, gives up in the end, and does not count the waiting as failures', function (): void {
    config()->set('queue.default', 'database');
    config()->set('killboard.rsi.requests_per_minute', 0);
    [$vex] = unknownPilots('Sample_Vex');
    Http::fake(['robertsspaceindustries.com/*' => Http::response('', 500)]);

    RefreshPlayerProfile::dispatch($vex);

    foreach (range(1, 4) as $turn) {
        workOnce();
        $this->travel(2)->hours();
    }

    config()->set('killboard.rsi.requests_per_minute', 10);

    foreach (range(1, 12) as $failure) {
        workOnce();
        $this->travel(61)->minutes();

        expect(DB::table('jobs')->count())->toBe($failure < 12 ? 1 : 0);
    }

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(askedOfRsi())->toHaveCount(12);
});

it('asks RSI nothing when the profile was looked up while the job was waiting in the queue', function (): void {
    config()->set('queue.default', 'database');
    [$vex] = unknownPilots('Sample_Vex');
    Http::fake();

    RefreshPlayerProfile::dispatch($vex);
    $this->travel(10)->seconds();
    $vex->update(['profile_checked_at' => now()]);
    workOnce();

    Http::assertNothingSent();
    expect(DB::table('jobs')->count())->toBe(0);
});
