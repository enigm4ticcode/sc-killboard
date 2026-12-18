<?php

namespace App\Jobs;

use App\Models\Ship;
use App\Services\Ships\ShipCatalog;
use App\Services\Ships\ShipSource;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Looks up the real name, size and picture of a ship that was just seen for the first time. When the API
 * does not know it yet, ships:sync asks again every day.
 */
class SyncShip implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800];

    public int $uniqueFor = 7200;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Ship $ship) {}

    public function uniqueId(): string
    {
        return (string) $this->ship->id;
    }

    public function handle(ShipSource $source, ShipCatalog $catalog): void
    {
        $details = $source->find($this->ship->class_name);

        if ($details !== null) {
            $catalog->update($details);
        }

        $catalog->linkVariants();
        $catalog->linkSameNames();

        FetchShipImage::dispatch($this->ship->refresh());
    }
}
