<?php

namespace App\Services\Kills;

use Illuminate\Support\Str;

/**
 * Versions of the Windows app: which ones may still report kills, and which one is current.
 */
final class AppVersion
{
    public const PATTERN = '/^\d+(\.\d+){1,3}([-+][0-9A-Za-z.+-]+)?$/';

    public static function isOutdated(string $version): bool
    {
        // ".NET" appends the commit after a plus sign, which version_compare would read as "older".
        return version_compare(Str::before($version, '+'), (string) config('killboard.app.minimum_version'), '<');
    }

    /**
     * @return array{version: string, url: string|null}|null
     */
    public static function latest(): ?array
    {
        $version = config('killboard.app.version');

        return blank($version) ? null : ['version' => $version, 'url' => config('killboard.app.download_url')];
    }
}
