<?php

namespace App\Services\Places;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use UnexpectedValueException;

/**
 * Where the places come from: the Star Citizen Wiki's API, which follows the game's files and knows new places
 * within days of a patch. Nothing here writes to the database. Answers are data from other people: every field
 * is checked before it is used, and what is no real place is left out.
 *
 * @phpstan-type Details array{system: string, name: string, kind: string, code: string|null, parent: string|null, children: int}
 */
class PlaceSource
{
    /** The most the API gives at once. */
    private const int PAGE_SIZE = 200;

    /** The list had 11 pages of about 350 KB in December 2026. */
    private const int MAX_PAGES = 100;

    private const int MAX_PAGE_BYTES = 10 * 1024 * 1024;

    /**
     * Every usable entry of the list, page by page and one request per second. A list without any is a broken one:
     * the API changed its form, or is being filled again.
     *
     * @return Generator<int, Details>
     *
     * @throws ConnectionException|RequestException|UnexpectedValueException
     */
    public function all(): Generator
    {
        $page = 0;
        $isUsable = false;

        do {
            if ($page++ > 0) {
                Sleep::for(1)->second();
            }

            [$places, $lastPage] = $this->page($page);

            foreach ($places as $place) {
                $details = is_array($place) ? $this->details($place) : null;

                if ($details !== null) {
                    $isUsable = true;

                    yield $details;
                }
            }
        } while ($page < $lastPage);

        if (! $isUsable) {
            throw new UnexpectedValueException('The place list holds no place this site can read.');
        }
    }

    /**
     * @return array{array<array-key, mixed>, int} the entries and the number of the last page
     */
    private function page(int $number): array
    {
        $answer = Http::withUserAgent(config('killboard.user_agent'))->acceptJson()->connectTimeout(5)->timeout(20)
            ->retry(3, 2000)
            ->get(config('killboard.places.api_url'), ['page' => ['size' => self::PAGE_SIZE, 'number' => $number]])
            ->throw();

        // Asks for the size first: reading a page that is far too big would end the whole command.
        $isReadable = $answer->toPsrResponse()->getBody()->getSize() <= self::MAX_PAGE_BYTES;
        $places = $isReadable ? $answer->json('data') : null;
        $lastPage = $isReadable ? $answer->json('meta.last_page') : null;

        if (! is_array($places) || ! is_int($lastPage) || $lastPage > self::MAX_PAGES) {
            throw new UnexpectedValueException("Page {$number} of the place list is not in the expected form.");
        }

        return [$places, $lastPage];
    }

    /**
     * @param  array<array-key, mixed>  $place
     * @return Details|null
     */
    private function details(array $place): ?array
    {
        $name = $this->text($place['name'] ?? null, PlaceText::MAX_NAME);
        $system = $this->text($place['system'] ?? null, PlaceText::MAX_SYSTEM);
        $kind = $this->text($place['type']['name'] ?? null, 48);

        if ($name === null || $system === null || $kind === null
            || $this->isStandIn($name) || $this->isStandIn($system) || $this->isRock($kind, $place['hide_in_starmap'] ?? null)) {
            return null;
        }

        $name = PlaceText::name($name);
        $system = PlaceText::system($system);
        $children = $place['child_count'] ?? null;

        return $name === null || $system === null ? null : [
            'system' => $system,
            'name' => $name,
            'kind' => $kind,
            'code' => $this->text($place['tag']['name'] ?? null, 64),
            'parent' => $this->text($place['parent']['name'] ?? null, 96),
            'children' => is_int($children) ? $children : 0,
        ];
    }

    /**
     * Asteroids. The ones people can travel to and find on their map stay: they are bases and wrecks with a
     * name of their own, such as "RAB-KILO".
     */
    private function isRock(string $kind, mixed $isHidden): bool
    {
        return $kind === 'Asteroid' || (str_starts_with($kind, 'Asteroid') && $isHidden !== false);
    }

    /**
     * What stands in the list while a place has no real name yet.
     */
    private function isStandIn(string $name): bool
    {
        foreach (config('places.ignored_names') as $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    private function text(mixed $value, int $maxLength): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' || mb_strlen($value) > $maxLength ? null : $value;
    }
}
