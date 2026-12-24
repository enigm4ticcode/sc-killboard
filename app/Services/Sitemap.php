<?php

namespace App\Services;

use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The lists of addresses search engines are given: an index (/sitemap.xml) that names one or more files for every
 * kind of page. A file holds no more addresses than search engines read, and nothing robots.txt keeps them away from.
 *
 * Single kills are left out on purpose: they are millions of pages that differ in a few names only, and the pages of
 * pilots, ships and places lead to every one of them.
 */
class Sitemap
{
    /** The kinds of pages; each has numbered files of its own, such as "sitemap-pilots-2.xml". */
    public const array KINDS = ['pages', 'ships', 'places', 'organizations', 'pilots'];

    /** The pages that are always there: the names of their routes, each with what its address says besides. */
    private const array FIXED_PAGES = [
        ['home', []],
        ['kills.index', []],
        ['leaderboards', []],
        ['leaderboards', ['kills' => 'confirmed']],
        ['app', []],
        ['how', []],
        ['legal', []],
        ['terms', []],
    ];

    private const string XML_NAMESPACE = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /** Holds the name the lists are kept under now. refresh() changes it, and no list kept before is read again. */
    private const string EDITION_KEY = 'sitemap.edition';

    /**
     * The index: the address of every file there is.
     */
    public function index(): string
    {
        return $this->remembered('sitemap.index', function (): string {
            $files = [];

            foreach (self::KINDS as $kind) {
                for ($number = 1; $number <= $this->filesOf($kind); $number++) {
                    $files[] = route('sitemap.file', [$kind, $number], absolute: false);
                }
            }

            return self::document('sitemapindex', 'sitemap', $files);
        });
    }

    /**
     * One file of addresses, or null when this kind has no file of that number.
     */
    public function file(string $kind, int $number): ?string
    {
        if (! in_array($kind, self::KINDS, true) || $number < 1 || $number > $this->filesOf($kind)) {
            return null;
        }

        return $this->remembered("sitemap.{$kind}.{$number}", fn (): string => self::document(
            'urlset', 'url', $this->addresses($kind, ($number - 1) * self::perFile(), self::perFile()),
        ));
    }

    /**
     * Has every list built anew for the next request. For a pilot who was taken off the board: their name must not
     * stay in a list until the hour is over. It reaches the machines that share the cache store; with the file store
     * that is the machine this runs on, and the others follow within the hour.
     */
    public function refresh(): void
    {
        $this->cache()->forever(self::EDITION_KEY, Str::random(8));
    }

    private function filesOf(string $kind): int
    {
        $addresses = $this->remembered("sitemap.{$kind}.count", fn (): int => match ($kind) {
            'pages' => count(self::FIXED_PAGES),
            'ships' => $this->ships()->count(),
            'places' => count($this->places()),
            'organizations' => Organization::query()->count(),
            'pilots' => $this->pilots()->count(),
        });

        return (int) ceil($addresses / self::perFile());
    }

    /**
     * Always in the same order. Ships, organizations and pilots go by age, so an address stays in its file while new
     * ones are added behind it.
     *
     * @return list<string>
     */
    private function addresses(string $kind, int $skip, int $take): array
    {
        return match ($kind) {
            'pages' => array_map(fn (array $page): string => route($page[0], $page[1], absolute: false), self::FIXED_PAGES),
            'ships' => array_map(
                fn (string $className): string => route('ships.show', $className, absolute: false),
                self::slice($this->ships(), 'class_name', $skip, $take),
            ),
            'places' => array_slice($this->places(), $skip, $take),
            'organizations' => array_map(
                fn (string $spectrumId): string => route('organizations.show', $spectrumId, absolute: false),
                self::slice(Organization::query(), 'spectrum_id', $skip, $take),
            ),
            'pilots' => array_map(
                fn (string $name): string => route('players.show', $name, absolute: false),
                self::slice($this->pilots(), 'name', $skip, $take),
            ),
        };
    }

    /**
     * Ships with a page of their own. A class name that is listed as another ship only leads to that ship's page.
     *
     * @return Builder<Ship>
     */
    private function ships(): Builder
    {
        return Ship::query()->whereNull('listed_as_id');
    }

    /**
     * Everybody but the pilots who asked to be taken off the board.
     *
     * @return Builder<Player>
     */
    private function pilots(): Builder
    {
        return Player::query()->whereNull('removed_key');
    }

    /**
     * Every star system a kill was reported from, each followed by its places. Their pages exist because of the kills
     * alone, so the kills are asked; the answer is kept, because finding it means going through all of them.
     *
     * Only the live servers are asked, like the numbers on these pages: a place that is known from a test server
     * alone has a page that counts no kills, and that is nothing to send a search engine to.
     *
     * Only kills that are on the board are asked: a ship its credited pilot blew up from its own controls is no kill
     * (KillStanding::AtControls), and a place that is known from such ships alone has no page at all.
     *
     * @return list<string>
     */
    private function places(): array
    {
        return $this->remembered('sitemap.places', function (): array {
            $addresses = [];
            $system = null;

            $found = Kill::query()->onTheBoard()->live()->whereNotNull('system')->select('system', 'place')->distinct()
                ->orderBy('system')->orderBy('place')->toBase()->get();

            foreach ($found as $row) {
                if ($row->system !== $system) {
                    $system = $row->system;
                    $addresses[] = route('systems.show', $system, absolute: false);
                }

                if ($row->place !== null) {
                    $addresses[] = route('places.show', [$system, $row->place], absolute: false);
                }
            }

            return $addresses;
        });
    }

    /**
     * @param  Builder<Ship>|Builder<Organization>|Builder<Player>  $rows
     * @return list<string>
     */
    private static function slice(Builder $rows, string $column, int $skip, int $take): array
    {
        return $rows->orderBy('id')->offset($skip)->limit($take)->pluck($column)->all();
    }

    /**
     * Every address starts with the site's own address, whichever address the request came to, and is escaped: an
     * address may hold an "&".
     *
     * @param  list<string>  $paths
     */
    private static function document(string $root, string $entry, array $paths): string
    {
        $site = rtrim((string) config('app.url'), '/');
        $lines = array_map(
            fn (string $path): string => "<{$entry}><loc>".htmlspecialchars($site.$path, ENT_XML1 | ENT_QUOTES, 'UTF-8')."</loc></{$entry}>",
            $paths,
        );

        return implode("\n", ['<?xml version="1.0" encoding="UTF-8"?>', '<'.$root.' xmlns="'.self::XML_NAMESPACE.'">', ...$lines, "</{$root}>", '']);
    }

    private static function perFile(): int
    {
        return max(1, (int) config('killboard.sitemap.addresses_per_file'));
    }

    /**
     * Kept under the name of the current edition. A request that was still building a list when refresh() ran keeps
     * it under the old name, where nobody reads it.
     *
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    private function remembered(string $key, Closure $build): mixed
    {
        $edition = (string) $this->cache()->get(self::EDITION_KEY);

        return $this->cache()->remember("{$key}.{$edition}", (int) config('killboard.sitemap.cache_seconds'), $build);
    }

    private function cache(): Repository
    {
        return Cache::store(config('killboard.cache_store'));
    }
}
