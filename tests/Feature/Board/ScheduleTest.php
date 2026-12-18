<?php

use App\Models\AppLink;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

it('deletes app links that were never approved in time', function () {
    foreach (['old' => now()->subMinute(), 'open' => now()->addMinutes(10)] as $name => $expiresAt) {
        AppLink::query()->create(['device_code_hash' => hash('sha256', $name), 'user_code' => $name, 'device_name' => 'Test PC', 'expires_at' => $expiresAt]);
    }

    collect(app(Schedule::class)->events())
        ->firstOrFail(fn (Event $event): bool => $event->description === 'delete expired app links')
        ->run(app());

    expect(AppLink::query()->pluck('user_code')->all())->toBe(['open']);
});

it('deletes expired cache entries and locks', function () {
    foreach (['old' => now()->subMinute(), 'good' => now()->addMinutes(10)] as $key => $expiresAt) {
        DB::table('cache')->insert(['key' => $key, 'value' => '', 'expiration' => $expiresAt->getTimestamp()]);
        DB::table('cache_locks')->insert(['key' => $key, 'owner' => 'x', 'expiration' => $expiresAt->getTimestamp()]);
    }

    collect(app(Schedule::class)->events())
        ->firstOrFail(fn (Event $event): bool => $event->description === 'delete expired cache entries')
        ->run(app());

    expect(DB::table('cache')->whereIn('key', ['old', 'good'])->pluck('key')->all())->toBe(['good'])
        ->and(DB::table('cache_locks')->whereIn('key', ['old', 'good'])->pluck('key')->all())->toBe(['good']);
});

it('deletes sessions that have ended every hour', function () {
    config()->set('session.driver', 'database');

    foreach (['ended' => now()->subMinutes(config('session.lifetime') + 1), 'open' => now()->subMinutes(10)] as $id => $lastUsed) {
        DB::table('sessions')->insert(['id' => $id, 'payload' => '', 'last_activity' => $lastUsed->getTimestamp()]);
    }

    $event = collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event): bool => str_contains((string) $event->command, 'session:garbage-collect'));

    expect($event->expression)->toBe('0 * * * *');

    $this->artisan('session:garbage-collect')->assertSuccessful();

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['open']);
});

it('lets every machine delete expired page data from its own disk, one run at a time', function () {
    $task = collect(app(Schedule::class)->events())
        ->firstOrFail(fn (Event $event): bool => str_contains((string) $event->command, 'page-cache:prune'));

    // The locks are in the cache all machines share, so a lock without the machine's name would stop the others.
    expect($task->expression)->toBe('*/5 * * * *')
        ->and($task->onOneServer)->toBeFalse()
        ->and($task->withoutOverlapping)->toBeTrue()
        ->and($task->mutexName())->toEndWith(gethostname());
});
