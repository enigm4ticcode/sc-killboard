<?php

namespace App\Console\Commands;

use App\Services\Places\PlaceCatalog;
use App\Services\Places\PlaceRenamer;
use App\Services\Places\PlaceSource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use UnexpectedValueException;

/**
 * Keeps the places up to date by itself: the game gets new star systems, moons and stations with its patches.
 * Also fills an empty table. Nothing is ever removed, and an API that fails half-way only means fewer updates today.
 */
#[Signature('places:sync')]
#[Description('Update all places from the Star Citizen Wiki and give stored kills the names that became known')]
class SyncPlaces extends Command
{
    public function handle(PlaceSource $source, PlaceCatalog $catalog, PlaceRenamer $renamer): int
    {
        $places = [];
        $isComplete = true;

        try {
            foreach ($source->all() as $details) {
                $places[] = $details;
            }
        } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
            report($exception);
            $this->components->error('The place list stopped after '.count($places)." places: {$exception->getMessage()}");
            $isComplete = false;
        }

        $catalog->update($places, $isComplete);
        $renamed = $renamer->rename();

        $this->components->info(count($places)." places read, {$renamed} kills got a better place name.");

        return $isComplete ? self::SUCCESS : self::FAILURE;
    }
}
