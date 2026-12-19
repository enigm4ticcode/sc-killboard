<?php

namespace App\Jobs;

use App\Services\Pictures\Pictures;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Deletes one of the site's own copies of a picture from the bucket, unless a pilot or an organization shows it
 * after all. The page "Legal and privacy" promises that the copy of a removed pilot goes, so a bucket that does
 * not answer is asked again, for as long as a day.
 */
class DiscardPicture implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [60, 600, 3600, 21600, 57600];

    public int $timeout = 30;

    /**
     * @param  string  $kind  Pictures::PILOTS or Pictures::ORGANIZATIONS
     */
    public function __construct(public readonly string $kind, public readonly string $hash) {}

    /**
     * @throws ConnectionException|RequestException
     */
    public function handle(Pictures $pictures): void
    {
        $pictures->deleteUnlessShown($this->kind, $this->hash);
    }
}
