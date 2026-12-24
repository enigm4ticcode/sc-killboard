<?php

use App\Jobs\RefreshAppReleases;
use App\Jobs\RefreshServerStatus;
use App\Jobs\RelayToOwner;
use App\Jobs\ReleaseHeldKills;
use App\Jobs\RenameKillPlaces;
use App\Models\AppLink;
use App\Models\AuditEntry;
use App\Models\EndedChannel;
use App\Models\Place;
use App\Models\Ship;
use App\Services\AccountRemoval;
use App\Services\Audit\AuditLog;
use App\Services\Backups\BackupStore;
use App\Services\Discord\OwnerRelay;
use App\Services\Kills\Bans;
use App\Services\Kills\Protections;
use App\Services\Pictures\Pictures;
use App\Services\Places\PlaceRenamer;
use App\Services\Terms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
| What the site does by itself. "onOneServer" matters as soon as there is more than one machine.
*/

// Whatever happens to the database, at most the last quarter of an hour is lost.
Schedule::command('database:backup')->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer()
    ->when(fn (): bool => app(BackupStore::class)->isSetUp());

// New ships appear with the patches, every other week; a day is early enough.
Schedule::command('ships:sync')->dailyAt('05:30')->withoutOverlapping(60)->onOneServer();

// A new installation gets its pictures within minutes instead of the next morning.
Schedule::command('ships:sync')->everyFifteenMinutes()->withoutOverlapping(60)->onOneServer()
    ->when(fn (): bool => Ship::query()->whereNotNull('details_synced_at')->doesntExist());

// New places come with the patches too, and the same goes for an installation without any.
Schedule::command('places:sync')->dailyAt('05:15')->withoutOverlapping(60)->onOneServer();

Schedule::command('places:sync')->everyFifteenMinutes()->withoutOverlapping(60)->onOneServer()
    ->when(fn (): bool => Place::query()->doesntExist());

// Corrections in config/places.php arrive with a deploy; the kills that are already stored should not wait for the night.
Schedule::job(new RenameKillPlaces)->everyFifteenMinutes()->onOneServer()
    ->when(fn (): bool => app(PlaceRenamer::class)->hasNewCorrections());

Schedule::job(new RefreshServerStatus)->everyFiveMinutes()->onOneServer();

// A new release of the Windows app reaches the apps without a deploy. Six requests an hour, a tenth of what GitHub
// allows without an account.
Schedule::job(new RefreshAppReleases)->everyTenMinutes()->onOneServer();

// The site's own copies of pilots' pictures: those that wait for a turn, and all from before the site made copies. A
// few every minute, never a burst (App\Services\Rsi\Pace), and no process is started while there is nothing to do.
Schedule::command('pictures:catch-up')->everyMinute()->withoutOverlapping(10)->onOneServer()
    ->when(fn (): bool => app(Pictures::class)->hasWork());

// Feedback and the log, for the owner's channels in Discord. Nothing is queued while nothing waits.
Schedule::job(new RelayToOwner)->everyMinute()->onOneServer()
    ->when(fn (): bool => app(OwnerRelay::class)->hasWork());

// Kills that appear later: when their time comes, their pages are made anew and Discord gets them.
Schedule::job(new ReleaseHeldKills)->everyMinute()->onOneServer()
    ->when(fn (): bool => app(Protections::class)->hasWork());

Schedule::call(fn () => AuditEntry::query()->where('created_at', '<', now()->subDays(AuditLog::KEEP_DAYS))->delete())
    ->name('delete old log entries')->dailyAt('04:05')->onOneServer();

Schedule::call(fn () => EndedChannel::query()->where('created_at', '<', now()->subDays(EndedChannel::KEEP_DAYS))->delete())
    ->name('delete old notices of ended channels')->dailyAt('04:10')->onOneServer();

Schedule::call(fn () => Terms::forget())->name('delete old agreements to the terms of use')->dailyAt('04:10')->onOneServer();

Schedule::call(function (): void {
    app(AccountRemoval::class)->finish();
    app(Bans::class)->forget();
})->name('delete what was kept for bans that are over')->dailyAt('04:15')->onOneServer();

Schedule::call(fn () => AppLink::query()->where('expires_at', '<', now())->delete())
    ->name('delete expired app links')->dailyAt('04:10')->onOneServer();

// The database only drops what expired when somebody asks for that very entry, and rate limits are rarely asked for twice.
Schedule::call(function (): void {
    foreach (['table', 'lock_table'] as $table) {
        DB::table(config("cache.stores.database.{$table}"))->where('expiration', '<', now()->getTimestamp())->delete();
    }
})->name('delete expired cache entries')->dailyAt('04:15')->onOneServer();

Schedule::command('queue:prune-failed', ['--hours' => 24 * 14])->dailyAt('04:20')->onOneServer();

// A session that has ended is otherwise deleted only when a later request that uses a session draws the lot, and most
// requests use none (StartSessionWhenNeeded). It holds a network address, so it does not wait for that.
Schedule::command('session:garbage-collect')->hourly()->onOneServer();

// The page data is on each machine's own disk (config/killboard.php, cache_store), and the file cache only drops what
// expired when somebody asks for that very entry. So every machine cleans up after itself: no "onOneServer", and a
// lock that carries the machine's name, because the locks are in the database that all machines share.
Schedule::command('page-cache:prune')->everyFiveMinutes()->withoutOverlapping(10)
    ->createMutexNameUsing('framework/schedule-page-cache-prune-'.gethostname());
