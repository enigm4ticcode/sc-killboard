<?php

namespace App\Services\Pictures;

use GdImage;

/**
 * Makes the site's own copy of a pilot's picture or an organization's emblem: square, small, WebP. What comes in
 * was uploaded to a profile by anybody, so nothing is unpacked before its header was looked at.
 */
class PictureMaker
{
    /** The pages show these pictures at 112 pixels at most, and RSI has them 165 wide. */
    private const int SIDE = 160;

    private const int QUALITY = 80;

    /** Decoding takes 4 bytes per pixel whatever the file size: this is 16 MB. */
    private const int MAX_PIXELS = 4_000_000;

    private const int MIN_SIDE = 16;

    /** A camera writes its notes into the first blocks of the file. Nothing is looked for further in than this. */
    private const int NOTES_WITHIN = 131072;

    /** "Orientation" among the notes of a camera (Exif): a number from 1 to 8, where 1 is upright. */
    private const int ORIENTATION = 0x0112;

    /**
     * @return string|null the copy, or null when the bytes are no picture the site can show
     */
    public function make(string $bytes): ?string
    {
        if (! $this->isUsable($bytes)) {
            return null;
        }

        $picture = @imagecreatefromstring($bytes);

        if ($picture === false) {
            return null;
        }

        // The middle of the picture, as wide as it is high, and never made bigger.
        $part = min(imagesx($picture), imagesy($picture));
        $side = min(self::SIDE, $part);

        $copy = imagecreatetruecolor($side, $side);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);

        imagecopyresampled(
            $copy, $picture, 0, 0,
            intdiv(imagesx($picture) - $part, 2), intdiv(imagesy($picture) - $part, 2),
            $side, $side, $part, $part,
        );

        ob_start();
        imagewebp($this->upright($copy, self::orientation($bytes)), null, self::QUALITY);

        return (string) ob_get_clean();
    }

    /**
     * A camera held on its side stores the picture as the sensor saw it, with a note that says how to turn it. A
     * browser follows the note when it shows RSI's page. The copy carries no note, so it is turned here, or the
     * pilot would lie on their side. The small square is turned after it was cut: the middle of a picture stays
     * its middle however it is turned, and turning 160 pixels costs next to nothing.
     *
     * @param  int  $orientation  as Exif counts it: 2, 4, 5 and 7 are mirrored, and 3 to 8 are turned
     */
    private function upright(GdImage $copy, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($copy, IMG_FLIP_HORIZONTAL);
        }

        // By this much against the clock, which is the way imagerotate() turns.
        $turn = [3 => 180, 4 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0;

        return $turn === 0 ? $copy : (imagerotate($copy, $turn, 0) ?: $copy);
    }

    /**
     * How a JPEG says it has to be turned, and 1 (upright) for everything else and when it says nothing. The file
     * is a row of blocks, each with its kind and its length, and the camera's notes are one of the first. They are
     * read by hand: it is one number, and the server has no Exif extension. The lengths in the file were written
     * by somebody else, so nothing is read past the end of the bytes.
     */
    private static function orientation(string $bytes): int
    {
        $end = min(strlen($bytes), self::NOTES_WITHIN);
        $at = 2;

        // A block begins with FF and its kind. DA is the picture itself: no notes come after it.
        while (str_starts_with($bytes, "\xFF\xD8") && $at + 4 <= $end && $bytes[$at] === "\xFF" && $bytes[$at + 1] !== "\xDA") {
            if ($bytes[$at + 1] === "\xFF") {
                $at++;

                continue;
            }

            $length = unpack('n', $bytes, $at + 2)[1];

            if ($bytes[$at + 1] === "\xE1" && substr($bytes, $at + 4, 6) === "Exif\0\0") {
                return self::orientationIn(substr($bytes, $at + 10, max(0, $length - 8)));
            }

            $at += 2 + max(2, $length);
        }

        return 1;
    }

    /**
     * @param  string  $notes  the camera's notes: "II" or "MM" for the order of the bytes in a number, 42, the
     *                         place of the list, and the list with 12 bytes for each note: what it is, its type, how many, the value
     */
    private static function orientationIn(string $notes): int
    {
        $order = substr($notes, 0, 2);
        [$short, $long] = $order === 'II' ? ['v', 'V'] : ['n', 'N'];

        if (! in_array($order, ['II', 'MM'], true) || strlen($notes) < 8 || unpack($short, $notes, 2)[1] !== 42) {
            return 1;
        }

        $list = unpack($long, $notes, 4)[1];
        $count = $list + 2 <= strlen($notes) ? unpack($short, $notes, $list)[1] : 0;

        for ($note = $list + 2; $count-- > 0 && $note + 12 <= strlen($notes); $note += 12) {
            if (unpack($short, $notes, $note)[1] === self::ORIENTATION) {
                $orientation = unpack($short, $notes, $note + 8)[1];

                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }

        return 1;
    }

    /**
     * Reads only the header, so a tiny file that claims to be a gigantic picture is never unpacked.
     */
    private function isUsable(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return false;
        }

        [$width, $height] = $info;

        return min($width, $height) >= self::MIN_SIDE && $width * $height <= self::MAX_PIXELS;
    }
}
