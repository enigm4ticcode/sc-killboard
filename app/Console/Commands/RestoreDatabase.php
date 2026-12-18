<?php

namespace App\Console\Commands;

use App\Services\Backups\BackupStore;
use App\Services\Backups\DatabaseDump;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;

use function Laravel\Prompts\confirm;

#[Signature('database:restore {name : The file in the bucket, such as killboard-2026-12-24-181500.dump} {--force : Do not ask, and go on if the present database cannot be copied first}')]
#[Description('Replace the database with a copy from the private bucket in Cloudflare R2')]
class RestoreDatabase extends Command
{
    public function handle(BackupStore $store, DatabaseDump $dump): int
    {
        $name = $this->argument('name');

        if (! preg_match('/^killboard-[0-9-]+\.dump$/', $name)) {
            $this->components->error('This is not the name of a copy. They look like killboard-2026-12-24-181500.dump.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! confirm("Replace everything in the database with {$name}? Newer kills and accounts are gone then.", default: false)) {
            return self::FAILURE;
        }

        // The way back, if this was the wrong copy.
        if ($this->call('database:backup') !== self::SUCCESS && ! $this->option('force')) {
            $this->components->error('Nothing was changed. --force restores without a copy of the present database.');

            return self::FAILURE;
        }

        $path = tempnam(sys_get_temp_dir(), 'restore');

        try {
            $store->get($name, $path);
            $dump->restore($path);
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error("Nothing was changed: {$exception->getMessage()}");

            return self::FAILURE;
        } finally {
            File::delete($path);
        }

        Cache::store(config('killboard.cache_store'))->flush();
        $this->components->info("The database is as it was in {$name}.");
        $this->call('migrate', ['--force' => true]);
        $this->call('ships:sync');
        $this->components->warn('What was taken back since that copy is there again. Do it once more: accounts banned or deleted, PCs disconnected, false reports removed, pilots removed or released.');

        return self::SUCCESS;
    }
}
