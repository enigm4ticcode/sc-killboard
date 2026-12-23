<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * A moment in words, for a text the server writes: it does not know the reader's time zone, so it names its own.
 */
final class UtcTime
{
    public static function say(CarbonInterface $at, ?string $locale = null): string
    {
        return $at->utc()->locale(str_replace('-', '_', $locale ?? app()->getLocale()))->isoFormat('LLL').' UTC';
    }
}
