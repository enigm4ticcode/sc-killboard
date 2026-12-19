<?php

namespace App\Services\Kills;

use App\Services\AppReleases;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;

/**
 * Versions of the Windows app: which ones may still report kills, and which one is current (App\Services\AppReleases).
 */
final class AppVersion
{
    public const PATTERN = '/^\d+(\.\d+){1,3}([-+][0-9A-Za-z.+-]+)?$/';

    public static function isOutdated(string $version): bool
    {
        // ".NET" appends the commit after a plus sign, which version_compare would read as "older".
        return version_compare(Str::before($version, '+'), self::minimum(), '<');
    }

    public static function minimum(): string
    {
        return app(AppReleases::class)->minimumVersion();
    }

    /**
     * @return array{version: string, url: string|null}|null
     */
    public static function latest(): ?array
    {
        $newest = app(AppReleases::class)->newest();

        return $newest === null ? null : ['version' => $newest['version'], 'url' => $newest['url']];
    }

    /**
     * An outdated app may send something this version cannot read, so a request checks its version first. The app
     * then keeps its kills and shows nothing but the update.
     */
    public static function refuseOutdated(mixed $version): void
    {
        if (is_string($version) && preg_match(self::PATTERN, $version) === 1 && self::isOutdated($version)) {
            throw new HttpResponseException(response()->json([
                'error' => 'update_required',
                'message' => 'This version of the app is too old. Update it to keep reporting kills.',
                'latest' => self::latest(),
            ], 426));
        }
    }
}
