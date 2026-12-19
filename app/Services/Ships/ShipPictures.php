<?php

namespace App\Services\Ships;

use App\Models\ShipImage;
use App\Services\Rsi\Pace;
use GdImage;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Downloads a ship picture and keeps our own small WebP copies of it. The address comes from other sites,
 * so only known hosts are ever asked and nothing is decoded before it was looked at.
 */
class ShipPictures
{
    public const string SMALL = 'small';

    public const string LARGE = 'large';

    private const int SMALL_WIDTH = 416;

    private const int SMALL_HEIGHT = 256;

    private const int LARGE_WIDTH = 1280;

    private const int MAX_BYTES = 15 * 1024 * 1024;

    /** Decoding takes 4 bytes per pixel whatever the file size: this is 64 MB. A 4K screenshot has 8 million. */
    private const int MAX_PIXELS = 16_000_000;

    private const int MIN_SIDE = 100;

    private const int MAX_REDIRECTS = 3;

    private const int QUALITY = 82;

    public function __construct(private readonly Pace $pace) {}

    /**
     * Fetches a picture and stores its copies.
     *
     * @return string|null the hash the copies are stored under, or null when there is no usable picture there
     *
     * @throws ConnectionException|RequestException when the other side has a problem right now; worth another try later
     */
    public function keep(string $url): ?string
    {
        $bytes = $this->download($url);

        return $bytes === null ? null : $this->store($bytes);
    }

    private function download(string $url): ?string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (! $this->isAllowed($url)) {
                return null;
            }

            // Some ship pictures are on RSI's hosts. During a break RSI asked for, those wait like everything else.
            if (preg_match('~^https://([a-z0-9-]+\.)*robertsspaceindustries\.com/~i', $url) === 1 && $this->pace->pausedFor() > 0) {
                throw new ConnectionException('RSI asked for a break, and it is not over yet.');
            }

            $response = Http::withUserAgent(config('killboard.user_agent'))->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false, 'stream' => true])
                ->get($url);

            if ($response->redirect()) {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->header('Location')));

                continue;
            }

            if ($response->serverError() || $response->tooManyRequests()) {
                $response->throw();
            }

            return $response->successful() ? $this->read($response) : null;
        }

        return null;
    }

    /**
     * The host has to be followed by the path at once: no port, no user name, nothing two programs could read differently.
     */
    private function isAllowed(string $url): bool
    {
        return preg_match('~^https://([a-z0-9.-]+)/~i', $url, $parts) === 1
            && in_array(strtolower($parts[1]), config('killboard.ships.image_hosts'), true);
    }

    /**
     * Reads the body piece by piece and gives up as soon as it is too big, whatever size it was announced with.
     */
    private function read(Response $response): ?string
    {
        $body = $response->toPsrResponse()->getBody();
        $announced = $response->header('Content-Length');
        $bytes = '';

        while (! $body->eof() && ($piece = $body->read(65536)) !== '') {
            $bytes .= $piece;

            if (strlen($bytes) > self::MAX_BYTES) {
                return null;
            }
        }

        // Half a JPEG still opens, with the rest of the ship in grey.
        if (ctype_digit($announced) && (int) $announced !== strlen($bytes)) {
            throw new ConnectionException('The picture arrived incomplete.');
        }

        return $bytes;
    }

    private function store(string $bytes): ?string
    {
        if (! $this->isUsable($bytes)) {
            return null;
        }

        $hash = hash('sha256', $bytes);

        if (ShipImage::query()->where('hash', $hash)->count() === 2) {
            return $hash;
        }

        $picture = @imagecreatefromstring($bytes);

        if ($picture === false) {
            return null;
        }

        foreach ([self::SMALL => $this->small($picture), self::LARGE => $this->large($picture)] as $size => $copy) {
            ShipImage::query()->createOrFirst(['hash' => $hash, 'size' => $size], [
                'width' => imagesx($copy),
                'height' => imagesy($copy),
                'contents' => base64_encode($this->webp($copy)),
            ]);
        }

        return $hash;
    }

    /**
     * Reads only the header, so a tiny file that claims to be a gigantic picture is never unpacked.
     */
    private function isUsable(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return false;
        }

        [$width, $height] = $info;

        return min($width, $height) >= self::MIN_SIDE && $width * $height <= self::MAX_PIXELS;
    }

    /**
     * Fills the whole frame and cuts off what sticks out, equally on both sides.
     */
    private function small(GdImage $picture): GdImage
    {
        $scale = min(imagesx($picture) / self::SMALL_WIDTH, imagesy($picture) / self::SMALL_HEIGHT);

        return $this->resized(
            $picture, self::SMALL_WIDTH, self::SMALL_HEIGHT,
            (int) round(self::SMALL_WIDTH * $scale), (int) round(self::SMALL_HEIGHT * $scale),
        );
    }

    /**
     * The whole picture, made narrower when it is very wide and never made bigger.
     */
    private function large(GdImage $picture): GdImage
    {
        $width = min(self::LARGE_WIDTH, imagesx($picture));
        $height = max(1, (int) round(imagesy($picture) * $width / imagesx($picture)));

        return $this->resized($picture, $width, $height, imagesx($picture), imagesy($picture));
    }

    /**
     * Copies the middle part of the picture into a new one of the given size, see-through areas included.
     */
    private function resized(GdImage $picture, int $width, int $height, int $partWidth, int $partHeight): GdImage
    {
        $copy = imagecreatetruecolor($width, $height);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);

        imagecopyresampled(
            $copy, $picture, 0, 0,
            intdiv(imagesx($picture) - $partWidth, 2), intdiv(imagesy($picture) - $partHeight, 2),
            $width, $height, $partWidth, $partHeight,
        );

        return $copy;
    }

    private function webp(GdImage $picture): string
    {
        ob_start();
        imagewebp($picture, null, self::QUALITY);

        return (string) ob_get_clean();
    }
}
