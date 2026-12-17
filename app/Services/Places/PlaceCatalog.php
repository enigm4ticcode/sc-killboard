<?php

namespace App\Services\Places;

use App\Models\Place;
use App\Models\PlaceCode;
use Illuminate\Support\Facades\DB;

/**
 * The places the site knows: what places:sync stored, completed by the lists in config/places.php. Every
 * answer is read from the database, so a sync in another process counts from the next question on.
 *
 * @phpstan-import-type Details from PlaceSource
 *
 * @phpstan-type Known array{systems: array<string, string>, places: array<string, array{system: string, place: string}>}
 */
class PlaceCatalog
{
    /** Entries that stand for a whole star system. */
    private const array SYSTEM_KINDS = ['SolarSystem', 'Star'];

    private const array BODY_KINDS = ['Planet', 'Moon'];

    /** Everything else carries the code of the planet or city it is at. */
    private const array KINDS_WITH_A_CODE = [...self::BODY_KINDS, 'LandingZone', 'Manmade', 'Manmade_VisibleOnInteraction'];

    /** "stanton1b": the star system, the number of the planet and the letter of the moon. */
    private const string BODY_CODE = '/^([a-z]+)(\d+[a-z]?)$/';

    private const int ROWS_AT_ONCE = 500;

    /**
     * Stores what the API says. Nothing is ever removed. Whose code it is when several places claim one, and which
     * places are gone, can only be told from the complete list, so one that broke off half-way adds but changes nothing.
     *
     * @param  list<Details>  $list
     */
    public function update(array $list, bool $isComplete): void
    {
        $owners = $this->codeOwners($list);
        $places = $this->places($list, $owners);
        $codes = $this->codes($list, $owners);

        // Two machines that store the same rows in a different order would wait for each other forever.
        ksort($places, SORT_STRING);
        ksort($codes, SORT_STRING);

        DB::transaction(function () use ($places, $codes, $isComplete): void {
            foreach (array_chunk($places, self::ROWS_AT_ONCE) as $rows) {
                $isComplete
                    ? Place::query()->upsert($rows, ['system', 'name_key'], ['name', 'kind', 'updated_at'])
                    : Place::query()->insertOrIgnore($rows);
            }

            foreach (array_chunk($codes, self::ROWS_AT_ONCE) as $rows) {
                $isComplete
                    ? PlaceCode::query()->upsert($rows, ['code'], ['system', 'place'])
                    : PlaceCode::query()->insertOrIgnore($rows);
            }
        });
    }

    /**
     * What these words stand for, and everything config/places.php knows.
     *
     * @param  list<string>  $words  in the form of PlaceText::word()
     * @return Known
     */
    public function known(array $words): array
    {
        $systems = config('places.systems');
        $places = $this->byCode(config('places.known'));

        foreach (PlaceCode::query()->whereKey($words)->get() as $code) {
            if ($code->place === null) {
                $systems[$code->code] = $code->system;
            } else {
                $places[$code->code] = ['system' => $code->system, 'place' => $code->place];
            }
        }

        return ['systems' => $systems, 'places' => array_replace($places, $this->byCode(config('places.corrections')))];
    }

    /**
     * The known places with these names in their proper spelling, by name and star system: two systems can have
     * a place of the same name.
     *
     * @param  list<string>  $keys  in the form of PlaceText::key()
     * @return array<string, array<string, string>>
     */
    public function named(array $keys): array
    {
        $learned = [];

        foreach (Place::query()->whereIn('name_key', $keys)->get() as $place) {
            $learned[$place->system][] = $place->name;
        }

        $named = [];

        // The later list wins.
        foreach ([config('places.known'), $learned, config('places.stations'), config('places.corrections')] as $list) {
            foreach ($list as $system => $names) {
                foreach ($names as $name) {
                    $named[PlaceText::key($name)][$system] = $name;
                }
            }
        }

        return array_intersect_key($named, array_flip($keys));
    }

    /**
     * The only station whose name starts with this address: "CRU-L1" -> "CRU-L1 Ambitious Dream Station". One that
     * got a new name is still here with the old one, which the last complete list no longer had.
     *
     * @return array{system: string, place: string}|null
     */
    public function stationAt(string $address): ?array
    {
        $found = Place::query()
            ->where('name_key', 'like', PlaceText::key($address).' %')
            ->where('kind', 'like', 'Manmade%')
            ->latest('updated_at')->limit(2)->get();

        $isOnlyOne = $found->count() === 1 || ($found->count() === 2 && $found[0]->updated_at->isAfter($found[1]->updated_at));

        return $isOnlyOne ? ['system' => $found[0]->system, 'place' => $found[0]->name] : null;
    }

    public function isSystem(?string $name): bool
    {
        return $name !== null && in_array($name, $this->known([PlaceText::word($name)])['systems'], true);
    }

    /**
     * Which place each code belongs to. Usually there is one claim. A planet beats a city on it, a city beats
     * its suburbs, and an abandoned test planet loses against the one that has moons and outposts. A code that
     * equals share names an area, not a place.
     *
     * @param  list<Details>  $list
     * @return array<string, Details>
     */
    private function codeOwners(array $list): array
    {
        $claims = [];

        foreach ($list as $details) {
            $code = PlaceText::word((string) $details['code']);

            // A station can carry the code of its planet, also while the planet itself has no name yet.
            $isOwn = in_array($details['kind'], self::BODY_KINDS, true)
                || PlaceText::word($details['name']) === $code
                || preg_match(self::BODY_CODE, $code) !== 1;

            if ($code !== '' && $isOwn && in_array($details['kind'], self::KINDS_WITH_A_CODE, true)) {
                $claims[$code]["{$details['system']}|{$details['name']}"] = $details;
            }
        }

        $owners = [];

        foreach ($claims as $code => $claimants) {
            $strength = static function (array $details) use ($code): array {
                $isBody = in_array($details['kind'], self::BODY_KINDS, true);

                return [$isBody, PlaceText::word($details['name']) === (string) $code, $isBody ? $details['children'] : 0];
            };

            usort($claimants, static fn (array $one, array $other): int => $strength($other) <=> $strength($one));

            if (count($claimants) === 1 || $strength($claimants[0]) > $strength($claimants[1])) {
                $owners[$code] = $claimants[0];
            }
        }

        return $owners;
    }

    /**
     * One entry for each name in a star system. A name used at several spots, such as "Derelict Outpost" or
     * "Contested Zone", is left out: it does not tell which of them is meant.
     *
     * @param  list<Details>  $list
     * @param  array<string, Details>  $owners
     * @return array<string, array{system: string, name: string, name_key: string, kind: string, created_at: string, updated_at: string}>
     */
    private function places(array $list, array $owners): array
    {
        $places = [];
        $spots = [];
        // The same for the whole list, so a place with an older time was not in it.
        $now = now()->toDateTimeString();

        foreach ($list as $details) {
            if (in_array($details['kind'], self::SYSTEM_KINDS, true) || $this->isLeftover($details, $owners)) {
                continue;
            }

            $key = PlaceText::key($details['name']);
            $id = "{$details['system']}|{$key}";
            $places[$id] ??= [
                'system' => $details['system'], 'name' => $details['name'], 'name_key' => $key, 'kind' => $details['kind'],
                'created_at' => $now, 'updated_at' => $now,
            ];
            $spots[$id][(string) $details['parent']] = true;
        }

        return array_filter($places, static fn (string $id): bool => count($spots[$id]) === 1, ARRAY_FILTER_USE_KEY);
    }

    /**
     * A planet or moon whose code belongs to another one.
     *
     * @param  Details  $details
     * @param  array<string, Details>  $owners
     */
    private function isLeftover(array $details, array $owners): bool
    {
        $owner = $owners[PlaceText::word((string) $details['code'])] ?? $details;

        return in_array($details['kind'], self::BODY_KINDS, true) && $owner['name'] !== $details['name'];
    }

    /**
     * @param  list<Details>  $list
     * @param  array<string, Details>  $owners
     * @return array<string, array{code: string, system: string, place: string|null}>
     */
    private function codes(array $list, array $owners): array
    {
        $codes = [];
        $add = static function (string $code, string $system, ?string $place) use (&$codes): void {
            $codes[$code] ??= ['code' => $code, 'system' => $system, 'place' => $place];
        };

        // The systems by their own names come first: nothing else may take those words.
        foreach ($list as $details) {
            $add(PlaceText::word($details['system']), $details['system'], null);
        }

        foreach ($owners as $code => $owner) {
            $add((string) $code, $owner['system'], $owner['name']);
        }

        foreach ($list as $details) {
            if (in_array($details['kind'], self::SYSTEM_KINDS, true)) {
                $add(PlaceText::word((string) $details['code']), $details['system'], null);
            }
        }

        // A list that broke off may lack these, and a planet with a wrong code must not take their names.
        foreach (config('places.systems') as $system) {
            $add(PlaceText::word($system), $system, null);
        }

        // "Manfred1" is Nyx I, so "manfred" means Nyx, and the game's log calls the same planet "nyx1".
        foreach ($owners as $code => $owner) {
            if (in_array($owner['kind'], self::BODY_KINDS, true) && preg_match(self::BODY_CODE, (string) $code, $parts) === 1) {
                $add($parts[1], $owner['system'], null);
                $add(PlaceText::word($owner['system']).$parts[2], $owner['system'], $owner['name']);
            }
        }

        unset($codes['']);

        return $codes;
    }

    /**
     * @param  array<string, array<string, string>>  $list  names by star system and code
     * @return array<string, array{system: string, place: string}>
     */
    private function byCode(array $list): array
    {
        $places = [];

        foreach ($list as $system => $names) {
            foreach ($names as $code => $name) {
                $places[$code] = ['system' => $system, 'place' => $name];
            }
        }

        return $places;
    }
}
