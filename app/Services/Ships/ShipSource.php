<?php

namespace App\Services\Ships;

use App\Enums\ShipKind;
use App\Models\Ship;
use App\Services\Rsi\Pace;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * Where ship data and pictures come from: the Star Citizen Wiki's API, which follows the game's files and
 * knows new ships within days of a patch, the wiki itself, and RSI's ship matrix. Nothing here writes to
 * the database. Answers are data from other people: every field is checked before it is used.
 *
 * @phpstan-type Details array{class_name: string, name: string|null, manufacturer_code: string|null, manufacturer_name: string|null, kind: ShipKind|null, length: float|null, beam: float|null, image_source_url: string|null}
 */
class ShipSource
{
    /** Width of the copies the wiki makes of its pictures that suits us. Originals are often 4K and 20 times the size. */
    private const int PICTURE_WIDTH = 1280;

    private const string MATRIX_KEY = 'ships.matrix-pictures';

    public function __construct(private readonly Pace $pace) {}

    /**
     * Every ship on the API's list, page by page and one request per second.
     *
     * @return Generator<int, Details>
     *
     * @throws ConnectionException|RequestException|UnexpectedValueException
     */
    public function all(): Generator
    {
        $page = 0;

        do {
            if ($page++ > 0) {
                Sleep::for(1)->second();
            }

            $answer = $this->http()->retry(3, 2000)->get(config('killboard.ships.api_url'), ['page' => ['number' => $page]])->throw();
            $ships = $answer->json('data');
            $lastPage = $answer->json('meta.last_page');

            if (! is_array($ships) || ! is_int($lastPage)) {
                throw new UnexpectedValueException("Page {$page} of the ship list is not in the expected form.");
            }

            foreach ($ships as $ship) {
                $details = is_array($ship) ? $this->details($ship) : null;

                if ($details !== null) {
                    yield $details;
                }
            }
        } while ($page < $lastPage);
    }

    /**
     * One ship by its class name. This also finds ships the list leaves out, such as event editions.
     *
     * @return Details|null null when the API does not know the ship (yet)
     *
     * @throws ConnectionException|RequestException
     */
    public function find(string $className): ?array
    {
        $answer = $this->http()->get(config('killboard.ships.api_url').'/'.rawurlencode($className));

        if ($answer->notFound()) {
            return null;
        }

        $ship = $answer->throw()->json('data');
        $details = is_array($ship) ? $this->details($ship) : null;

        // The API also answers to names, so make sure that it is this ship.
        return $details !== null && strcasecmp($details['class_name'], $className) === 0 ? $details : null;
    }

    /**
     * The main picture of the wiki page with this ship name.
     *
     * @throws ConnectionException|RequestException
     */
    public function wikiPicture(string $shipName): ?string
    {
        $picture = $this->http()->get(config('killboard.ships.wiki_api_url'), [
            'action' => 'query',
            'format' => 'json',
            'formatversion' => 2,
            'redirects' => 1,
            'prop' => 'pageimages',
            'piprop' => 'thumbnail',
            'pithumbsize' => 1200,
            // "|" separates titles in the wiki's API.
            'titles' => str_replace('|', ' ', $shipName),
        ])->throw()->json('query.pages.0.thumbnail.source');

        return $this->text($picture, 500);
    }

    /**
     * The picture RSI's own ship list has for this name. The list is 5 MB, so what we need of it is kept for a day.
     *
     * @throws ConnectionException|RequestException
     */
    public function matrixPicture(string $shipName): ?string
    {
        $pictures = Cache::get(self::MATRIX_KEY);

        if (! is_array($pictures)) {
            $pictures = $this->allMatrixPictures();

            // An empty answer is a broken one; ask again for the next ship instead of believing it for a day.
            if ($pictures !== []) {
                Cache::put(self::MATRIX_KEY, $pictures, now()->addDay());
            }
        }

        return $pictures[self::plain($shipName)] ?? null;
    }

    /**
     * The list is RSI's, so it is not asked for during a break RSI asked for (App\Services\Rsi\Pace). That counts
     * as RSI not answering: the ship is looked at again later.
     *
     * @return array<string, string> address by simplified ship name
     *
     * @throws ConnectionException|RequestException
     */
    private function allMatrixPictures(): array
    {
        if ($this->pace->pausedFor() > 0) {
            throw new ConnectionException('RSI asked for a break, and it is not over yet.');
        }

        $ships = $this->http()->get(config('killboard.ships.matrix_url'))->throw()->json('data');
        $pictures = [];

        foreach (is_array($ships) ? $ships : [] as $ship) {
            $name = $this->text($ship['name'] ?? null, 96);
            $picture = $this->text($ship['media'][0]['images']['slideshow_wide'] ?? null, 500);

            if ($name !== null && $picture !== null) {
                $pictures[self::plain($name)] = $picture;
            }
        }

        return $pictures;
    }

    /**
     * @param  array<string, mixed>  $ship
     * @return Details|null
     */
    private function details(array $ship): ?array
    {
        $className = $this->text($ship['class_name'] ?? null, 96);

        if ($className === null) {
            return null;
        }

        return [
            'class_name' => $className,
            'name' => $this->name($ship),
            'manufacturer_code' => $this->text($ship['manufacturer']['code'] ?? null, 12),
            'manufacturer_name' => $this->text($ship['manufacturer']['name'] ?? null, 64),
            'kind' => $this->kind($ship),
            'length' => $this->metres($ship['sizes']['length'] ?? null),
            'beam' => $this->metres($ship['sizes']['beam'] ?? null),
            'image_source_url' => $this->picture($ship['images'][0] ?? null),
        ];
    }

    /**
     * "Freelancer" for the "MISC Freelancer": the wiki puts the maker's code before some names and not before others.
     *
     * @param  array<string, mixed>  $ship
     */
    private function name(array $ship): ?string
    {
        $name = $this->text($ship['name'] ?? null, 96);
        $code = $this->text($ship['manufacturer']['code'] ?? null, 12);

        return $name === null || $code === null ? $name : Str::chopStart($name, $code.' ');
    }

    /**
     * @param  array<string, mixed>  $ship
     */
    private function kind(array $ship): ?ShipKind
    {
        return match (true) {
            // Power suits are marked as ground vehicles too.
            ($ship['is_power_suit'] ?? false) === true => ShipKind::Suit,
            ($ship['is_gravlev'] ?? false) === true => ShipKind::Gravlev,
            ($ship['is_vehicle'] ?? false) === true => ShipKind::Ground,
            ($ship['is_spaceship'] ?? false) === true => ShipKind::Ship,
            default => null,
        };
    }

    /**
     * The address of a copy about as wide as we show it, or of the original when there is no such copy.
     */
    private function picture(mixed $image): ?string
    {
        if (! is_array($image)) {
            return null;
        }

        $original = $this->text($image['original_url'] ?? null, 500);
        $thumbnail = $this->text($image['thumbnail_url'] ?? null, 500);
        $isWikiCopy = $thumbnail !== null && str_starts_with($thumbnail, 'https://media.starcitizen.tools/thumb/');

        if ($isWikiCopy && ($image['original_width'] ?? 0) > self::PICTURE_WIDTH) {
            return preg_replace('~/\d+px-([^/]+)$~', '/'.self::PICTURE_WIDTH.'px-$1', $thumbnail);
        }

        return $original ?? $thumbnail;
    }

    private function text(mixed $value, int $maxLength): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' || mb_strlen($value) > $maxLength ? null : $value;
    }

    private function metres(mixed $value): ?float
    {
        return is_numeric($value) && $value > 0 && $value < 10000 ? (float) $value : null;
    }

    /**
     * "San'tok.yāi" and "Santokyai" are the same name.
     */
    private static function plain(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($name)));
    }

    private function http(): PendingRequest
    {
        return Http::withUserAgent(config('killboard.user_agent'))->acceptJson()->connectTimeout(5)->timeout(20);
    }
}
