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
