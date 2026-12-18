<?php

namespace App\Console\Commands;

use Generator;
use Illuminate\Cache\FileStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Runs every five minutes on every machine (routes/console.php). The file cache deletes an entry that is past its
 * time only when somebody asks for that very entry again. The page of a pilot or a place that nobody opens a second
 * time would stay on the disk for ever, and a crawler that walks through all of them would fill it.
 *
 * Deleted is only what the cache itself would call expired, by its own rule: a file begins with the second its time is
 * over (Illuminate\Cache\FileStore). That holds for a lock kept in the same folder too: one that is still held has time
 * left. Locks in a folder of their own are not looked at: a lock is deleted when it is released.
 *
 * The folders stay, at most 65,792 of them: the cache looks whether a folder is there and then writes into it, and
 * would fail if the folder went in between.
 */
#[Signature('page-cache:prune')]
#[Description('Delete page data that is past its time from the file cache of this machine')]
class PrunePageCache extends Command
{
    /** The length of the second an entry ends at, as FileStore writes it in front of the entry. */
    private const int EXPIRY_LENGTH = 10;

    public function handle(): int
    {
        $store = Cache::store(config('killboard.cache_store'))->getStore();

        if (! $store instanceof FileStore) {
            $this->components->info('Page data is not kept in files here, so there is nothing to delete.');

            return self::SUCCESS;
        }

        $deleted = 0;
        $kept = 0;

        foreach (self::entries($store->getDirectory()) as $path) {
            if (self::deleteIfExpired($path)) {
                $deleted++;
            } else {
                $kept++;
            }
        }

        $this->components->info("Past their time and deleted: {$deleted}. Kept: {$kept}.");

        return self::SUCCESS;
    }

    /**
     * The files the cache itself wrote: it names an entry by forty hexadecimal digits and puts it into two folders
     * named by the first four ("ab/cd/abcd…"). Nothing else in the folder is looked at, and no link is followed.
     *
     * @return Generator<int, string>
     */
    private static function entries(string $directory): Generator
    {
        $directory = realpath($directory);

        if ($directory === false) {
            return;
        }

        foreach (self::names($directory, '/^[0-9a-f]{2}$/D') as $first) {
            foreach (self::names("{$directory}/{$first}", '/^[0-9a-f]{2}$/D') as $second) {
                foreach (self::names("{$directory}/{$first}/{$second}", "/^{$first}{$second}[0-9a-f]{36}$/D") as $file) {
                    yield "{$directory}/{$first}/{$second}/{$file}";
                }
            }
        }
    }

    /**
     * @return list<string> what in this folder has such a name; nothing when it is a link or is gone
     */
    private static function names(string $folder, string $pattern): array
    {
        $names = is_link($folder) ? false : @scandir($folder);

        return $names === false ? [] : array_values(preg_grep($pattern, $names));
    }

    /**
     * Whether the entry was past its time and is deleted. The file is locked the way the cache locks it to write, so
     * it is judged and deleted in one step and nobody gives it more time in between. A file that somebody is reading
     * or writing right now, that disappeared, or that does not begin like an entry of the cache is left alone.
     */
    private static function deleteIfExpired(string $path): bool
    {
        $file = is_link($path) ? false : @fopen($path, 'r+');

        if ($file === false) {
            return false;
        }

        try {
            if (! flock($file, LOCK_EX | LOCK_NB)) {
                return false;
            }

            $expiry = (string) fread($file, self::EXPIRY_LENGTH);

            return strlen($expiry) === self::EXPIRY_LENGTH && ctype_digit($expiry)
                && now()->getTimestamp() >= (int) $expiry
                && self::isStillAt($file, $path)
                && @unlink($path);
        } finally {
            fclose($file);
        }
    }

    /**
     * Whether the name still leads to the file that was read: the cache may have deleted that one and written a new
     * entry under the same name since it was opened.
     *
     * @param  resource  $file
     */
    private static function isStillAt($file, string $path): bool
    {
        clearstatcache(true, $path);

        $read = fstat($file);
        $named = @stat($path);

        return $read !== false && $named !== false && $read['ino'] === $named['ino'] && $read['dev'] === $named['dev'];
    }
}
