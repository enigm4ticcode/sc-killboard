<?php

namespace App\Jobs;

use App\Models\Ship;
use App\Services\Ships\ShipPictures;
use App\Services\Ships\ShipSource;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Finds a picture for a ship: the one the API names, else the one on the ship's wiki page, else the one in
 * RSI's ship matrix. Without any, the page shows the base ship's picture or a drawn outline.
 *
 * image_checked_at is set once every source gave a clear answer. When one could not be reached it stays
 * empty, which makes the next ships:sync look again.
 */
class FetchShipImage implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    /** ships:sync spreads these jobs over many minutes, so the lock has to outlive the wait. */
    public int $uniqueFor = 7200;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Ship $ship) {}

    public function uniqueId(): string
    {
        return (string) $this->ship->id;
    }

    public function handle(ShipSource $source, ShipPictures $pictures): void
    {
        $name = $this->ship->name;
        $unreachable = null;

        $places = [
            fn (): ?string => $this->ship->image_source_url,
            fn (): ?string => $source->wikiPicture($name),
            fn (): ?string => $source->matrixPicture($name),
        ];

        foreach ($places as $findAddress) {
            try {
                $address = $findAddress();
                $hash = $address === null ? null : $pictures->keep($address);
            } catch (ConnectionException|RequestException $exception) {
                $unreachable = $exception;

                continue;
            }

            if ($hash !== null) {
                $this->ship->update(['image_hash' => $hash, 'image_checked_at' => $unreachable === null ? now() : null]);

                return;
            }
        }

        if ($unreachable !== null) {
            throw $unreachable;
        }

        $this->ship->update(['image_checked_at' => now()]);
    }
}
