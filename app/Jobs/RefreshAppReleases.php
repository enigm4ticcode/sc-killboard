<?php

namespace App\Jobs;

use App\Services\AppReleases;
use App\Services\InstallerStore;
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

    public function handle(AppReleases $releases, InstallerStore $installers): void
    {
        $releases->refresh();

        // The version that stands in while GitHub has never named a release has no checksum, so nothing is copied.
        $newest = $releases->newest();
        if (isset($newest['url'], $newest['sha256']) && $installers->isSetUp()) {
            CopyInstaller::dispatch($newest['version'], $newest['url'], $newest['sha256']);
        }
    }
}
