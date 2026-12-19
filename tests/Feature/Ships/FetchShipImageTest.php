<?php

use App\Jobs\FetchShipImage;
use App\Models\Ship;
use App\Models\ShipImage;
use App\Services\Rsi\Pace;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

const API_PICTURE = 'https://media.starcitizen.tools/thumb/1/12/Asgard.jpg/1280px-Asgard.jpg.webp';
const WIKI_PICTURE = 'https://media.starcitizen.tools/thumb/3/34/Wiki.jpg/1280px-Wiki.jpg.webp';
const MATRIX_PICTURE = 'https://media.robertsspaceindustries.com/example/slideshow_wide.jpg';

function jpeg(int $width = 1600, int $height = 900): string
{
    $picture = imagecreatetruecolor($width, $height);
    imagefilledrectangle($picture, 0, 0, $width, $height, (int) imagecolorallocate($picture, 40, 90, 160));
    ob_start();
    imagejpeg($picture);

    return (string) ob_get_clean();
}

/**
 * A PNG header that announces a picture of this size, with nothing behind it.
 */
function hugePng(int $width, int $height): string
{
    $header = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

    return "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header));
}

/**
 * @param  array<string, mixed>  $answers
 */
function fakePictureSites(array $answers = []): void
{
    Http::fake([
        ...$answers,
        'starcitizen.tools/api.php*' => $answers['wiki'] ?? Http::response(['query' => ['pages' => [['title' => 'Asgard', 'missing' => true]]]]),
        'robertsspaceindustries.com/ship-matrix/index' => $answers['matrix'] ?? Http::response(['data' => []]),
    ]);
}

function shipWithPicture(string $url = API_PICTURE): Ship
{
    return Ship::factory()->create(['name' => 'Asgard', 'image_source_url' => $url]);
}

it('stores a small and a large copy of the picture', function () {
    fakePictureSites([API_PICTURE => Http::response($bytes = jpeg(1600, 900))]);
    $ship = shipWithPicture();

    FetchShipImage::dispatchSync($ship);

    $hash = hash('sha256', $bytes);
    expect($ship->fresh()->image_hash)->toBe($hash)
        ->and($ship->fresh()->image_checked_at)->not->toBeNull();

    $images = ShipImage::query()->where('hash', $hash)->get()->keyBy('size');
    expect($images)->toHaveCount(2);
    foreach (['small' => [416, 256], 'large' => [1280, 720]] as $size => $expected) {
        $info = getimagesizefromstring(base64_decode($images[$size]->contents));
        expect([$info[0], $info[1]])->toBe($expected)
            ->and($info['mime'])->toBe('image/webp')
            ->and([$images[$size]->width, $images[$size]->height])->toBe($expected);
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->hasHeader('User-Agent', config('killboard.user_agent')));
});

it('cuts the middle out of tall pictures and never enlarges', function () {
    $picture = imagecreatetruecolor(400, 1200);
    imagefilledrectangle($picture, 0, 0, 400, 1200, (int) imagecolorallocate($picture, 255, 0, 0));
    imagefilledrectangle($picture, 0, 450, 400, 750, (int) imagecolorallocate($picture, 0, 0, 255));
    ob_start();
    imagepng($picture);
    fakePictureSites([API_PICTURE => Http::response((string) ob_get_clean())]);

    FetchShipImage::dispatchSync(shipWithPicture());

    $images = ShipImage::query()->get()->keyBy('size');
    expect([$images['large']->width, $images['large']->height])->toBe([400, 1200]);
    $small = imagecreatefromstring(base64_decode($images['small']->contents));
    foreach ([[10, 10], [208, 128], [405, 245]] as [$x, $y]) {
        $color = imagecolorsforindex($small, imagecolorat($small, $x, $y));
        expect($color['blue'])->toBeGreaterThan(200)->and($color['red'])->toBeLessThan(60);
    }
});

it('shares copies between ships with the same picture', function () {
    fakePictureSites([API_PICTURE => fn () => Http::response(jpeg())]);

    FetchShipImage::dispatchSync($first = shipWithPicture());
    FetchShipImage::dispatchSync($second = shipWithPicture());

    expect($first->fresh()->image_hash)->toBe($second->fresh()->image_hash)
        ->and(ShipImage::query()->count())->toBe(2);
});

it('looks on the wiki and then in the ship matrix', function (array $answers, string $used) {
    fakePictureSites([...$answers, $used => Http::response($bytes = jpeg())]);
    $ship = Ship::factory()->create(['name' => 'Asgard Mk.II', 'image_source_url' => null]);

    FetchShipImage::dispatchSync($ship);

    expect($ship->fresh()->image_hash)->toBe(hash('sha256', $bytes));
    Http::assertSent(fn ($request): bool => $request->url() === $used);
})->with([
    'wiki page' => [fn () => ['wiki' => Http::response(['query' => ['pages' => [['thumbnail' => ['source' => WIKI_PICTURE]]]]])], WIKI_PICTURE],
    'ship matrix' => [fn () => ['matrix' => Http::response(['data' => [
        ['name' => 'Other', 'media' => [['images' => ['slideshow_wide' => 'https://media.robertsspaceindustries.com/other.jpg']]]],
        ['name' => 'ASGARD MK II ', 'media' => [['images' => ['slideshow_wide' => MATRIX_PICTURE]]]],
        ['name' => 'No picture', 'media' => []],
    ]])], MATRIX_PICTURE],
]);

it('asks for the ship matrix once a day, not once per ship', function () {
    fakePictureSites(['matrix' => Http::response(['data' => [['name' => 'Other', 'media' => [['images' => ['slideshow_wide' => MATRIX_PICTURE]]]]]])]);

    foreach (Ship::factory()->count(3)->create() as $ship) {
        FetchShipImage::dispatchSync($ship);
    }

    expect(Http::recorded(fn ($request): bool => str_contains($request->url(), 'ship-matrix')))->toHaveCount(1);
});

it('remembers that there is no picture', function () {
    fakePictureSites();
    $ship = Ship::factory()->create();

    FetchShipImage::dispatchSync($ship);

    expect($ship->fresh()->image_hash)->toBeNull()->and($ship->fresh()->image_checked_at)->not->toBeNull();
});

it('refuses anything that is not a normal picture', function (string $bytes) {
    fakePictureSites([API_PICTURE => Http::response($bytes)]);
    $ship = shipWithPicture();

    FetchShipImage::dispatchSync($ship);

    expect($ship->fresh()->image_hash)->toBeNull()->and(ShipImage::query()->count())->toBe(0);
})->with([
    'web page' => fn () => '<html><body>Not found</body></html>',
    'nothing' => fn () => '',
    'SVG' => fn () => '<svg xmlns="http://www.w3.org/2000/svg" width="900" height="600"><script>1</script></svg>',
    'decompression bomb' => fn () => hugePng(50000, 50000),
    'header only' => fn () => hugePng(800, 600),
    'tiny' => fn () => jpeg(20, 20),
    'too many bytes' => fn () => jpeg().str_repeat('x', 15 * 1024 * 1024),
]);

it('only ever asks known hosts over https', function (string $url) {
    fakePictureSites();
    $ship = shipWithPicture($url);

    FetchShipImage::dispatchSync($ship);

    expect($ship->fresh()->image_hash)->toBeNull();
    Http::assertNotSent(fn ($request): bool => $request->url() === $url);
})->with([
    'http://media.starcitizen.tools/a.jpg',
    'https://evil.example/a.jpg',
    'https://media.starcitizen.tools.evil.example/a.jpg',
    'https://media.starcitizen.tools@evil.example/a.jpg',
    'https://media.starcitizen.tools:8443/a.jpg',
    'https://169.254.169.254/latest/meta-data/',
    'file:///etc/passwd',
    'not a url',
]);

it('follows redirects to known hosts and no others', function (string $target, bool $stored) {
    fakePictureSites([
        API_PICTURE => Http::response('', 302, ['Location' => $target]),
        'https://media.starcitizen.tools/moved.jpg' => Http::response(jpeg()),
        '*' => Http::response(jpeg()),
    ]);
    $ship = shipWithPicture();

    FetchShipImage::dispatchSync($ship);

    expect($ship->fresh()->image_hash !== null)->toBe($stored);
})->with([
    ['https://media.starcitizen.tools/moved.jpg', true],
    ['/moved.jpg', true],
    ['http://127.0.0.1/secret', false],
    ['https://evil.example/a.jpg', false],
    'endless' => [API_PICTURE, false],
]);

it('keeps the old picture and tries again when a site is down', function (mixed $answer, string $exception) {
    fakePictureSites([API_PICTURE => $answer]);
    $ship = shipWithPicture();
    $ship->update(['image_hash' => 'old']);

    expect(fn () => FetchShipImage::dispatchSync($ship))->toThrow($exception);

    expect($ship->fresh()->image_hash)->toBe('old')->and($ship->fresh()->image_checked_at)->toBeNull();
})->with([
    'server error' => [fn () => Http::response('', 502), RequestException::class],
    'too many requests' => [fn () => Http::response('', 429), RequestException::class],
    'no connection' => [fn () => Http::failedConnection(), ConnectionException::class],
    'half a picture' => [fn () => Http::response(substr(jpeg(), 0, 2000), 200, ['Content-Length' => '9000']), ConnectionException::class],
]);

it('asks RSI for no ship list and no picture during a break RSI asked for, and looks again later', function (?string $namedPicture) {
    fakePictureSites([
        'matrix' => Http::response(['data' => [['name' => 'Asgard', 'media' => [['images' => ['slideshow_wide' => MATRIX_PICTURE]]]]]]),
        MATRIX_PICTURE => fn () => Http::response(jpeg()),
    ]);
    $ship = Ship::factory()->create(['name' => 'Asgard', 'image_source_url' => $namedPicture]);
    app(Pace::class)->pause();

    expect(fn () => FetchShipImage::dispatchSync($ship))->toThrow(ConnectionException::class)
        ->and(Http::recorded(fn ($request): bool => str_contains($request->url(), 'robertsspaceindustries.com')))->toHaveCount(0)
        ->and($ship->fresh())->image_hash->toBeNull()->image_checked_at->toBeNull();

    $this->travel(16)->minutes();
    FetchShipImage::dispatchSync($ship);

    expect($ship->fresh()->image_hash)->not->toBeNull();
})->with(['a picture RSI\'s ship list names' => [null], 'a picture on RSI\'s hosts that the API names' => [MATRIX_PICTURE]]);

it('uses another source while the first one is down, and looks again later', function () {
    fakePictureSites([
        API_PICTURE => Http::response('', 503),
        'wiki' => Http::response(['query' => ['pages' => [['thumbnail' => ['source' => WIKI_PICTURE]]]]]),
        WIKI_PICTURE => Http::response(jpeg()),
    ]);
    $ship = shipWithPicture();

    FetchShipImage::dispatchSync($ship);

    expect($ship->fresh()->image_hash)->not->toBeNull()->and($ship->fresh()->image_checked_at)->toBeNull();
});
