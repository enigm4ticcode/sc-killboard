<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** What the profile page of tests/Helpers/rsi.php names as the pilot's picture, and an emblem to go with it. */
const SAMPLE_FACE = 'https://robertsspaceindustries.com/media/def456/heap_infobox/Face.jpg';
const SAMPLE_EMBLEM = 'https://robertsspaceindustries.com/media/abc123/heap_infobox/Test-Logo.png';

/** Where the made-up bucket takes files, and what a copy is called in the database when a test has to name one. */
const SAMPLE_BUCKET = 'https://r2.example.com/sc-killboard-pictures';
const SAMPLE_COPY = '0123456789abcdef0123456789abcdef';

/**
 * A picture of one colour, as RSI would send it. Another shade of red is another picture.
 */
function samplePicture(int $width = 165, int $height = 165, int $red = 40): string
{
    $picture = imagecreatetruecolor($width, $height);
    imagefilledrectangle($picture, 0, 0, $width, $height, (int) imagecolorallocate($picture, $red, 90, 160));
    ob_start();
    imagejpeg($picture);

    return (string) ob_get_clean();
}

/**
 * A picture as a camera stores it when it is held another way than upright: 240 by 160 pixels in four colours, red
 * and green above blue and white, with the note that says how to turn it (the "Orientation" of Exif, 1 to 8).
 *
 * @param  string  $byteOrder  "MM" or "II": the two ways a camera writes its numbers
 */
function turnedPicture(int $orientation, string $byteOrder = 'MM'): string
{
    $picture = imagecreatetruecolor(240, 160);

    foreach ([[0, 0, 220, 30, 30], [120, 0, 30, 220, 30], [0, 80, 30, 30, 220], [120, 80, 255, 255, 255]] as [$x, $y, $red, $green, $blue]) {
        imagefilledrectangle($picture, $x, $y, $x + 119, $y + 79, (int) imagecolorallocate($picture, $red, $green, $blue));
    }

    ob_start();
    imagejpeg($picture, null, 95);
    $jpeg = (string) ob_get_clean();

    [$short, $long] = $byteOrder === 'II' ? ['v', 'V'] : ['n', 'N'];
    // One note in the list, which begins after these eight bytes: number 0x0112, a short number, one of them, its value.
    $notes = "Exif\0\0".$byteOrder.pack($short, 42).pack($long, 8).pack($short, 1)
        .pack($short, 0x0112).pack($short, 3).pack($long, 1).pack($short, $orientation).pack($short, 0).pack($long, 0);

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($notes) + 2).$notes.substr($jpeg, 2);
}

/**
 * The three secrets, as the live site has them.
 */
function setUpPictureBucket(): void
{
    config()->set('services.pictures', ['endpoint' => 'https://r2.example.com', 'key' => 'test-key', 'secret' => 'test-secret']);
}

/**
 * RSI with a profile page for every pilot and a picture at every address under /media, and a bucket that takes
 * everything. What a test puts in is asked first.
 *
 * @param  array<string, mixed>  $answers
 */
function fakeRsiAndBucket(array $answers = []): void
{
    Http::fake($answers + [
        SAMPLE_BUCKET.'/*' => Http::response(),
        'robertsspaceindustries.com/en/citizens/*' => fn (Request $request) => Http::response(rsiProfilePage(name: basename($request->url()))),
        // A new answer every time: one that was read once has nothing left for the next request.
        'robertsspaceindustries.com/media/*' => fn () => Http::response(samplePicture()),
    ]);
}

/**
 * What was sent to the bucket, in order: "PUT pilots/0123.webp".
 *
 * @return list<string>
 */
function sentToBucket(): array
{
    return Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), SAMPLE_BUCKET))
        ->map(fn (array $pair): string => $pair[0]->method().' '.substr($pair[0]->url(), strlen(SAMPLE_BUCKET) + 1))
        ->values()->all();
}

/**
 * The addresses RSI was asked for, in order.
 *
 * @return list<string>
 */
function askedOfRsi(): array
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'robertsspaceindustries.com'))
        ->map(fn (array $pair): string => $pair[0]->url())
        ->values()->all();
}
