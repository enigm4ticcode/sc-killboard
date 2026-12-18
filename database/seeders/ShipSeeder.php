<?php

namespace Database\Seeders;

use App\Models\Ship;
use App\Services\Ships\ShipCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

/**
 * The ships known when the site was built, so a new database recognises them without asking the wiki.
 * "ships:sync" keeps the list current afterwards and never loses to this file. It runs with every deploy, which
 * is also when class names that go by one name are listed as one ship.
 */
class ShipSeeder extends Seeder
{
    public function run(ShipCatalog $catalog): void
    {
        /** @var list<array<string, mixed>> $ships */
        $ships = File::json(database_path('data/ships.json'));

        foreach (array_chunk($ships, 100) as $chunk) {
            Ship::query()->insertOrIgnore(array_map(
                static fn (array $ship): array => [...$ship, 'created_at' => now(), 'updated_at' => now()],
                $chunk,
            ));
        }

        $catalog->linkSameNames();
    }
}
