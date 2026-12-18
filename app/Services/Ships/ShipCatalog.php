<?php

namespace App\Services\Ships;

use App\Jobs\SyncShip;
use App\Models\Ship;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The ships the site knows. A ship nobody has seen before gets an entry the moment it is reported, with a
 * name made from its class name; its details and picture follow in the background.
 *
 * @phpstan-import-type Details from ShipSource
 */
class ShipCatalog
{
    /**
     * The ship with this class name in any upper or lower case, newly created when it is unknown.
     */
    public function forClassName(string $className): Ship
    {
        $ship = $this->find($className) ?? $this->createStub($className);

        if ($ship->wasRecentlyCreated) {
            // Anybody can report a ship that does not exist. What is over the limit waits for ships:sync.
            RateLimiter::attempt(
                'new-ships', (int) config('killboard.ships.lookups_per_day'), fn () => SyncShip::dispatch($ship)->afterCommit(), 86400,
            );
        }

        return $ship;
    }

    /**
     * Stores what the API says about a ship. What it leaves out stays as it was, so a thin or broken answer
     * never blanks a name, a size or a picture.
     *
     * @param  Details  $details
     */
    public function update(array $details): Ship
    {
        $ship = $this->find($details['class_name']) ?? $this->createStub($details['class_name']);

        $ship->fill(array_filter([...$details, 'class_name' => null], static fn (mixed $value): bool => $value !== null));

        // A new picture: forget that we looked, and the next look fetches it. The old one stays up until then.
        if ($ship->isDirty('image_source_url')) {
            $ship->image_checked_at = null;
        }

        $ship->details_synced_at = now();
        $ship->save();

        return $ship;
    }

    /**
     * Points every variant at its base ship, whose picture it borrows while it has none of its own. The base
     * is the longest class name that the variant's name continues: ANVL_Asgard_Collector_Military -> ANVL_Asgard.
     */
    public function linkVariants(): void
    {
        $ships = Ship::query()->get(['id', 'class_name', 'base_ship_id']);
        $idsByClass = $ships->mapWithKeys(fn (Ship $ship): array => [strtolower($ship->class_name) => $ship->id]);

        foreach ($ships as $ship) {
            $baseId = null;
            $name = strtolower($ship->class_name);

            while ($baseId === null && ($end = strrpos($name, '_')) !== false) {
                $name = substr($name, 0, $end);
                $baseId = $idsByClass[$name] ?? null;
            }

            if ($ship->base_ship_id !== $baseId) {
                $ship->update(['base_ship_id' => $baseId]);
            }
        }
    }

    /**
     * Lists the class names that go by one name as one ship: the game has several for some ships (a paint, a
     * display model, an edition), and people know them by the name. The shortest class name stands for them
     * all, since the others continue it. Ships of different makers are never put together.
     */
    public function linkSameNames(): void
    {
        $ships = Ship::query()->get(['id', 'class_name', 'name', 'manufacturer_code', 'listed_as_id']);
        $sameName = $ships->groupBy(fn (Ship $ship): string => mb_strtolower($ship->name)."\n".strtolower((string) $ship->manufacturer_code));

        foreach ($sameName as $group) {
            $first = $group->sort(
                fn (Ship $one, Ship $other): int => [strlen($one->class_name), $one->class_name] <=> [strlen($other->class_name), $other->class_name],
            )->first();

            foreach ($group as $ship) {
                $listedAsId = $ship->is($first) ? null : $first->id;

                if ($ship->listed_as_id !== $listedAsId) {
                    $ship->update(['listed_as_id' => $listedAsId]);
                }
            }
        }
    }

    private function find(string $className): ?Ship
    {
        return Ship::query()->whereRaw('lower(class_name) = ?', [strtolower($className)])->first();
    }

    private function createStub(string $className): Ship
    {
        $code = preg_match('/^([A-Z]{3,5})_./', $className, $parts) === 1 ? $parts[1] : null;

        return Ship::query()->createOrFirst(['class_name' => $className], [
            'name' => self::readableName($code === null ? $className : substr($className, strlen($code) + 1)),
            'manufacturer_code' => $code,
            'manufacturer_name' => $code === null ? null : Ship::query()
                ->where('manufacturer_code', $code)->whereNotNull('manufacturer_name')->value('manufacturer_name'),
        ]);
    }

    /**
     * "Gladius_Dunlevy" -> "Gladius Dunlevy", "L22_AlphaWolf" -> "L22 Alpha Wolf", "890Jump" -> "890 Jump".
     */
    private static function readableName(string $className): string
    {
        $spaced = preg_replace('/(?<=[a-z])(?=[A-Z])|(?<=\d)(?=[A-Z][a-z])/', ' ', str_replace('_', ' ', $className));

        return trim((string) preg_replace('/\s+/', ' ', (string) $spaced));
    }
}
