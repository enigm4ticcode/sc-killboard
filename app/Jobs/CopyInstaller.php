<?php

namespace App\Jobs;

use App\Services\InstallerStore;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * Puts the newest installer where the Microsoft Store can take it from. Not retried when it fails: RefreshAppReleases
 * starts it again within ten minutes.
 */
class CopyInstaller implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $version, public readonly string $url, public readonly string $sha256) {}

    /**
     * @throws ConnectionException|RequestException
     */
    public function handle(InstallerStore $installers): void
    {
        $installers->copy($this->version, $this->url, $this->sha256);
    }
}
