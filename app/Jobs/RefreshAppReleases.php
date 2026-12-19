<?php

namespace App\Jobs;

use App\Services\AppReleases;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Not retried when it fails: the next one is never more than ten minutes away, and the last answer stays until then.
 */
class RefreshAppReleases implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public int $uniqueFor = 600;

    public function handle(AppReleases $releases): void
    {
        $releases->refresh();
    }
}
