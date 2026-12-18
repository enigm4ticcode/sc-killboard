<?php

namespace App\Console\Commands;

use App\Jobs\FetchShipImage;
use App\Jobs\SyncShip;
use App\Models\Ship;
use App\Models\ShipImage;
use App\Services\Ships\ShipCatalog;
use App\Services\Ships\ShipSource;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use UnexpectedValueException;

/**
 * Keeps ships and their pictures up to date by itself: the game gets new ones every other week. Also fills
 * an empty table. Nothing is ever removed, and an API that fails half-way only means fewer updates today.
 */
#[Signature('ships:sync')]
#[Description('Update all ships from the Star Citizen Wiki and fetch new or missing pictures')]
class SyncShips extends Command
{
    /** Pause between two background jobs, so the other sites are asked slowly. */
    private const int SECONDS_BETWEEN_JOBS = 2;

    public function handle(ShipSource $source, ShipCatalog $catalog): int
    {
        $failed = false;
        $updated = 0;

        try {
            foreach ($source->all() as $details) {
                $catalog->update($details);
                $updated++;
            }
        } catch (ConnectionException|RequestException|UnexpectedValueException $exception) {
            report($exception);
            $this->components->error("The ship list stopped after {$updated} ships: {$exception->getMessage()}");
            $failed = true;
        }

        $catalog->linkVariants();
        $catalog->linkSameNames();

        // In a random order, so that real ships get their turn even when somebody made up hundreds.
        $unknown = Ship::query()->whereNull('details_synced_at')->inRandomOrder()
            ->limit((int) config('killboard.ships.lookups_per_day'))->get();
        $pictureless = $this->withoutCurrentPicture();

        $this->spread($unknown, SyncShip::class);
        $this->spread($pictureless, FetchShipImage::class);

        $this->components->info(
            "{$updated} ships updated, {$unknown->count()} unknown to the API asked for again, {$pictureless->count()} pictures to fetch.",
        );

        $this->deleteUnusedPictures();

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Ships whose picture was not looked for yet or has changed, those without one that were last tried a while ago,
     * and those whose picture is not stored any more: a backup has none. A ship without details is left out: SyncShip
     * fetches its picture too.
     *
     * @return Collection<int, Ship>
     */
    private function withoutCurrentPicture(): Collection
    {
        return Ship::query()->whereNotNull('details_synced_at')
            ->where(fn ($query) => $query->whereNull('image_checked_at')->orWhere(fn ($query) => $query
                ->whereNull('image_hash')
                ->where('image_checked_at', '<=', now()->subDays((int) config('killboard.ships.retry_days'))))
                ->orWhere(fn ($query) => $query
                    ->whereNotNull('image_hash')
                    ->whereNotIn('image_hash', ShipImage::query()->select('hash'))))
            ->get();
    }

    /**
     * @param  Collection<int, Ship>  $ships
     * @param  class-string<SyncShip>|class-string<FetchShipImage>  $job
     */
    private function spread(Collection $ships, string $job): void
    {
        foreach ($ships->values() as $position => $ship) {
            $job::dispatch($ship)->delay(now()->addSeconds($position * self::SECONDS_BETWEEN_JOBS));
        }
    }

    /**
     * Pictures no ship shows any more. New ones are spared: FetchShipImage stores the picture first and
     * updates the ship after that.
     */
    private function deleteUnusedPictures(): void
    {
        ShipImage::query()
            ->where('created_at', '<', now()->subDay())
            ->whereNotIn('hash', Ship::query()->select('image_hash')->whereNotNull('image_hash'))
            ->delete();
    }
}
