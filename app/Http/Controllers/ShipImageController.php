<?php

namespace App\Http\Controllers;

use App\Models\ShipImage;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Sends one of our ship pictures from the database and leaves a copy in public/ship-images, where the web
 * server finds it next time without starting PHP.
 */
class ShipImageController extends Controller
{
    /**
     * The route only lets "{64 hex digits}-{small|large}.webp" through, so the name is safe as a file name.
     */
    public function __invoke(string $file): Response
    {
        [$hash, $size] = explode('-', basename($file, '.webp'));

        $contents = ShipImage::query()->where('hash', $hash)->where('size', $size)->value('contents');

        if ($contents === null) {
            // A plain answer: nobody reads an error page inside an image. Nobody may keep it either: Cloudflare makes
            // four hours of any shorter time, and the picture can be there a moment later.
            return response('', 404)->header('Cache-Control', 'no-store');
        }

        $bytes = (string) base64_decode($contents, true);

        $this->keepOnDisk($file, $bytes);

        return response($bytes)
            ->header('Content-Type', 'image/webp')
            ->header('Cache-Control', 'public, max-age=31536000, immutable');
    }

    /**
     * A disk that is full or read-only only means that PHP sends the picture again next time.
     */
    private function keepOnDisk(string $file, string $bytes): void
    {
        try {
            $folder = public_path('ship-images');
            File::ensureDirectoryExists($folder);

            if (File::isWritable($folder)) {
                // Written under another name and then renamed, so nobody is ever served half a file.
                File::replace("{$folder}/{$file}", $bytes, 0644);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
