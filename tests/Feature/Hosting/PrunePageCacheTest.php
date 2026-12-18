<?php

use Illuminate\Cache\FileStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
| A real file cache in a folder of its own, set up like the one of the live site: entries in "data", locks in "locks".
| Every test has a folder nobody else has, so that two runs at the same time do not delete each other's files. Its name
| is random and not uniqid(): that is the time, and two runs started at the same moment get the same.
*/

beforeEach(function (): void {
    $this->folder = storage_path('framework/testing/page-cache-'.Str::random(16));
    config([
        'killboard.cache_store' => 'file',
        'cache.stores.file.path' => "{$this->folder}/data",
        'cache.stores.file.lock_path' => "{$this->folder}/locks",
    ]);
});

afterEach(fn () => File::deleteDirectory($this->folder));

function pageCache(): FileStore
{
    return Cache::store('file')->getStore();
}

it('deletes the entries that are past their time and nothing else', function () {
    $cache = Cache::store('file');
    $cache->put('short', ['a'], 10);
    $cache->put('long', ['b'], 600);
    $cache->forever('forever', ['c']);
    // Two files, the answer and the moment it was made.
    $cache->flexible('facts', [5, 10], fn (): array => ['d']);
    $cache->lock('in another folder', 10)->get();

    // Files of somebody else that begin like an entry of long ago: beside an entry, and named like one but not where the cache would put it.
    $strangers = [dirname(pageCache()->path('short')).'/notes.txt', "{$this->folder}/data/".sha1('stray'), "{$this->folder}/data/.gitignore"];
    foreach ($strangers as $stranger) {
        File::put($stranger, '0000000001 is no entry');
    }

    $this->travel(11)->seconds();

    $this->artisan('page-cache:prune')
        ->expectsOutputToContain('Past their time and deleted: 3. Kept: 2.')
        ->assertSuccessful();

    expect(File::exists(pageCache()->path('short')))->toBeFalse()
        ->and(File::exists(pageCache()->path('facts')))->toBeFalse()
        ->and($cache->get('long'))->toBe(['b'])
        ->and($cache->get('forever'))->toBe(['c'])
        ->and(array_filter($strangers, File::exists(...)))->toBe($strangers)
        ->and(File::allFiles("{$this->folder}/locks"))->toHaveCount(1)
        ->and(File::allFiles("{$this->folder}/data", true))->toHaveCount(5);
});

it('leaves alone what does not begin with the second an entry ends at, like an entry that is just being written', function () {
    // The cache makes the file of a new entry and only then writes into it, so for a moment the file is empty.
    $files = [pageCache()->path('just being written') => '', pageCache()->path('written by somebody else') => 'This is no entry.'];

    foreach ($files as $file => $contents) {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, $contents);
    }

    $this->artisan('page-cache:prune')->expectsOutputToContain('Past their time and deleted: 0. Kept: 2.')->assertSuccessful();

    expect(array_filter(array_keys($files), File::exists(...)))->toHaveCount(2);
});

it('leaves a lock alone for as long as it is held', function () {
    config(['cache.stores.file.lock_path' => "{$this->folder}/data"]);
    Cache::store('file')->lock('held', 600)->get();
    Cache::store('file')->lock('of a worker that died', 10)->get();

    $this->travel(11)->seconds();
    $this->artisan('page-cache:prune')->expectsOutputToContain('Past their time and deleted: 1. Kept: 1.')->assertSuccessful();

    expect(Cache::store('file')->lock('held', 600)->get())->toBeFalse()
        ->and(File::allFiles("{$this->folder}/data"))->toHaveCount(1);
});

it('leaves an entry alone while somebody is writing it', function () {
    Cache::store('file')->put('short', ['a'], 10);
    $writer = fopen(pageCache()->path('short'), 'r+');
    flock($writer, LOCK_EX);

    $this->travel(11)->seconds();
    $this->artisan('page-cache:prune')->expectsOutputToContain('Past their time and deleted: 0.')->assertSuccessful();

    expect(File::exists(pageCache()->path('short')))->toBeTrue();
    fclose($writer);
});

it('goes on when it cannot open an entry, as when one is gone by the time its turn comes', function () {
    Cache::store('file')->put('short', ['a'], 10);
    $entry = pageCache()->path('short');
    // Named like an entry of the same folder, but nothing that can be opened as a file.
    File::makeDirectory(dirname($entry).'/'.substr(basename($entry), 0, 4).str_repeat('0', 36));

    $this->travel(11)->seconds();
    $this->artisan('page-cache:prune')->expectsOutputToContain('Past their time and deleted: 1. Kept: 1.')->assertSuccessful();

    expect(File::exists($entry))->toBeFalse();
});

it('follows no link out of its folder', function () {
    Cache::store('file')->put('short', ['a'], 10);
    $entry = pageCache()->path('short');
    $elsewhere = "{$this->folder}/elsewhere";
    File::moveDirectory(dirname($entry, 2), $elsewhere);
    symlink($elsewhere, dirname($entry, 2));

    $this->travel(11)->seconds();
    $this->artisan('page-cache:prune')->expectsOutputToContain('Past their time and deleted: 0.')->assertSuccessful();

    expect(File::allFiles($elsewhere))->toHaveCount(1);
});

it('does nothing where page data is not kept in files', function () {
    Cache::store('file')->put('short', ['a'], 10);
    config(['killboard.cache_store' => 'array']);

    $this->travel(11)->seconds();
    $this->artisan('page-cache:prune')->expectsOutputToContain('nothing to delete')->assertSuccessful();

    expect(File::exists(pageCache()->path('short')))->toBeTrue();
});
