<?php

namespace App\Jobs;

use App\Services\Places\PlaceRenamer;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Brings the place names of stored kills up to date: those at one code, or all of them. It is unique only until it
 * starts, because a name that changes while it runs needs another run.
 */
class RenameKillPlaces implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public int $uniqueFor = 3600;

    public function __construct(public readonly ?string $code = null) {}

    public function uniqueId(): string
    {
        return (string) $this->code;
    }

    public function handle(PlaceRenamer $renamer): void
    {
        $renamer->rename($this->code);
    }
}
