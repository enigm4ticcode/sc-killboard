<?php

namespace App\Jobs;

use App\Services\ServerStatus;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Not retried when it fails: the next one is never more than five minutes away.
 */
class RefreshServerStatus implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public int $uniqueFor = 300;

    public function handle(ServerStatus $servers): void
    {
        $servers->refresh();
    }
}
