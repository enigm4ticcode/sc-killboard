<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

/**
 * The Windows app's releases: the newest one, which every installed app offers, and the oldest version the site still
 * takes kills from. The releases are on GitHub (a tag "windows-v1.2.3" publishes one, .github/workflows/windows-app.yml),
 * so a release needs nothing but its tag. A scheduled job asks GitHub (refresh) and keeps the answer for good; a
 * request only reads it. While GitHub has never named a release, config/killboard.php (fly.toml) stands in.
 *
 * A release whose notes have the line "Update: forced" is a forced update: every older app has to update before it
 * may report kills again, as if KILLBOARD_APP_MINIMUM_VERSION had been raised to that release.
 */
class AppReleases
{
    private const string KEY = 'app-releases';

    /** Read through the pages' own cache, because the shared store may be the database. */
    private const string READ_KEY = 'board.app-releases';

    private const int READ_SECONDS = 60;

    /** The line the release workflow writes. Changing it in the notes on GitHub changes the kind of the release. */
    private const string FORCED = '/^update:\s*forced\b/im';

    /**
     * @return array{version: string, url: string|null, sha256: string|null}|null
     */
    public function newest(): ?array
    {
        $version = config('killboard.app.version');
        $fallback = blank($version) ? null : ['version' => (string) $version, 'url' => config('killboard.app.download_url'), 'sha256' => null];

        return $this->known()['newest'] ?? $fallback;
    }

    /**
     * Never above the newest release: an app could not update to a version that is not out yet.
     */
    public function minimumVersion(): string
    {
        $minimum = (string) config('killboard.app.minimum_version');
        $forced = $this->known()['forced'] ?? null;
        if ($forced !== null && version_compare($forced, $minimum, '>')) {
            $minimum = $forced;
        }

        $newest = $this->newest()['version'] ?? null;

        return $newest !== null && version_compare($minimum, $newest, '>') ? $newest : $minimum;
    }

    /**
     * One request for the hundred newest releases. When GitHub cannot be reached, the last answer stays.
     */
    public function refresh(): void
    {
        $releases = Http::withUserAgent(config('killboard.user_agent'))
            ->accept('application/vnd.github+json')
            ->timeout(config('killboard.app.github_timeout'))
            ->get(config('killboard.app.releases_url'), ['per_page' => 100])
            ->throw()
            ->json();

        if (! is_array($releases) || ! array_is_list($releases)) {
            throw new UnexpectedValueException('GitHub did not answer with a list of releases.');
        }

        /** @var Collection<int, array{version: string, url: string, sha256: string, forced: bool}> $usable */
        $usable = collect($releases)
            ->map(fn (mixed $release): ?array => is_array($release) ? $this->usable($release) : null)
            ->filter()
            ->sort(fn (array $a, array $b): int => version_compare($b['version'], $a['version']))
            ->values();
        $newest = $usable->first();

        Cache::forever(self::KEY, [
            'newest' => $newest === null ? null : ['version' => $newest['version'], 'url' => $newest['url'], 'sha256' => $newest['sha256']],
            'forced' => $usable->firstWhere('forced', true)['version'] ?? null,
        ]);
        Cache::store(config('killboard.cache_store'))->forget(self::READ_KEY);
    }

    /**
     * @return array{newest: array{version: string, url: string, sha256: string}|null, forced: string|null}|null
     */
    private function known(): ?array
    {
        return Cache::store(config('killboard.cache_store'))
            ->remember(self::READ_KEY, self::READ_SECONDS, fn (): ?array => Cache::get(self::KEY));
    }

    /**
     * A published release of the app, with its installer and the installer's SHA-256 as GitHub computed it. An
     * installed app only installs a file that matches it.
     *
     * @param  array<mixed>  $release
     * @return array{version: string, url: string, sha256: string, forced: bool}|null
     */
    private function usable(array $release): ?array
    {
        $tag = $release['tag_name'] ?? null;
        if (($release['draft'] ?? null) !== false || ($release['prerelease'] ?? null) !== false
            || ! is_string($tag) || preg_match('/^windows-v(\d+\.\d+\.\d+)$/', $tag, $match) !== 1) {
            return null;
        }

        $version = $match[1];
        $installer = collect(is_array($release['assets'] ?? null) ? $release['assets'] : [])
            ->first(fn (mixed $asset): bool => is_array($asset) && ($asset['name'] ?? null) === "SC-Killboard-Setup-{$version}.exe"
                && ($asset['state'] ?? null) === 'uploaded');
        $url = $installer['browser_download_url'] ?? null;
        $digest = $installer['digest'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://') || ! is_string($digest)
            || preg_match('/^sha256:([0-9a-f]{64})$/', $digest, $sha256) !== 1) {
            return null;
        }

        $notes = $release['body'] ?? null;

        return ['version' => $version, 'url' => $url, 'sha256' => $sha256[1], 'forced' => is_string($notes) && preg_match(self::FORCED, $notes) === 1];
    }
}
