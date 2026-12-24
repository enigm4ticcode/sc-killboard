<?php

namespace App\Jobs;

use App\Services\Kills\Protections;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Refreshes the pages of kills that are held since a moment ago or no longer are, and posts the latter in Discord.
 */
class ReleaseHeldKills implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public int $uniqueFor = 300;

    public function handle(Protections $protections): void
    {
        $protections->follow();
    }
}
