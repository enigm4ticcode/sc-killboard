<?php

namespace App\Console\Commands;

use App\Services\Backups\BackupStore;
use App\Services\Backups\DatabaseDump;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Number;
use Throwable;

/**
 * Runs every 15 minutes (routes/console.php). /up/backup tells whether it works.
 */
#[Signature('database:backup')]
#[Description('Copy the database to the private bucket in Cloudflare R2')]
class BackUpDatabase extends Command
{
    /** The cache entry with the time of the last good copy. */
    public const string LAST_COPY = 'backups.last_copy_at';

    public function handle(BackupStore $store, DatabaseDump $dump): int
    {
        if (! $store->isSetUp()) {
            $this->components->error('Backups are not set up (README, "Backups").');

            return self::FAILURE;
        }

        $name = 'killboard-'.now('UTC')->format('Y-m-d-His').'.dump';
        $path = tempnam(sys_get_temp_dir(), 'backup');

        try {
            $dump->write($path);
            $size = File::size($path);
            $store->put($name, $path);
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error("The database was not copied: {$exception->getMessage()}");

            return self::FAILURE;
        } finally {
            File::delete($path);
        }

        Cache::forever(self::LAST_COPY, now()->getTimestamp());
        $this->components->info("{$name} is in the bucket (".Number::fileSize($size).').');

        return self::SUCCESS;
    }
}
