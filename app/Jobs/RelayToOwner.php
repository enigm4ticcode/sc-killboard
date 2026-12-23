<?php

namespace App\Jobs;

use App\Services\Discord\OwnerRelay;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Posts waiting feedback and log entries in the owner's channels in Discord. One at a time, or two would post the same.
 */
class RelayToOwner implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public int $uniqueFor = 300;

    public function __construct()
    {
        $this->onQueue('discord');
    }

    public function handle(OwnerRelay $relay): void
    {
        $relay->run();
    }
}
