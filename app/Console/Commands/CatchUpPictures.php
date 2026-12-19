<?php

namespace App\Console\Commands;

use App\Services\Pictures\Pictures;
use App\Services\Pictures\PictureStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Runs every minute while there is something to do (routes/console.php). It makes the copies that wait, a few at
 * a time and in the same pace as every other request to RSI: those a look-up had no turn left for, and all the
 * pictures from before the site made copies. Their addresses are stored, so no profile is looked up for them.
 * It also lets go of the copies of pilots and organizations that no longer have a picture.
 */
#[Signature('pictures:catch-up')]
#[Description('Make the copies of pilot pictures and organization emblems that still wait')]
class CatchUpPictures extends Command
{
    public function handle(Pictures $pictures, PictureStore $store): int
    {
        if ($store->isMisspelled()) {
            $this->components->error(PictureStore::MISSPELLED);

            return self::FAILURE;
        }

        if (! $store->isSetUp()) {
            $this->components->info('The bucket for pictures is not set up (README, "Pilot pictures"), so there is nothing to do.');

            return self::SUCCESS;
        }

        $done = $pictures->catchUp();

        $this->components->info("{$done['followed']} brought up to date, {$done['forgotten']} without a picture cleared, {$done['waiting']} still wait.");

        return self::SUCCESS;
    }
}
