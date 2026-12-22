<?php

use App\Console\Commands\BackUpDatabase;
use App\Models\Kill;
use App\Services\Backups\BackupStore;
use App\Services\Backups\DatabaseDump;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\ExecutableFinder;

beforeEach(function (): void {
    $this->travelTo('2026-12-24 18:15:00');
    config()->set('services.backups', ['endpoint' => 'https://r2.example.com', 'bucket' => 'backups', 'key' => 'test-key', 'secret' => 'test-secret']);
});

function fakePostgres(string $contents = '215; 0 16386 TABLE DATA public kills owner'): void
{
    Process::fake(function (PendingProcess $process) use ($contents) {
        foreach ($process->command as $argument) {
            if (str_starts_with($argument, '--file=')) {
                file_put_contents(substr($argument, 7), 'the copy');
            }
        }

        return Process::result($process->command[1] === '--list' ? $contents : '');
    });
}

it('puts a copy of the database into the bucket', function (): void {
    fakePostgres();
    Http::fake(['https://r2.example.com/*' => Http::response()]);

    $this->artisan('database:backup')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://r2.example.com/backups/killboard-2026-12-24-181500.dump'
        && $request->body() === 'the copy'
        // Calculated with another program from the same key, time and contents.
        && $request->header('Authorization') === ['AWS4-HMAC-SHA256 Credential=test-key/20261224/auto/s3/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=3dd2b0d7d0934653b6e49075586ce012e9a95ede97cb4ba4db568930e73bebad']);
    Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === 'pg_dump'
        && in_array('--exclude-table-data=public.sessions', $process->command, true));
    $this->get('/up/backup')->assertOk();
});

it('tells when the last copy is too old, or there is none', function (): void {
    $this->get('/up/backup')->assertServiceUnavailable();

    Cache::forever(BackUpDatabase::LAST_COPY, now()->getTimestamp());
    $this->get('/up/backup')->assertOk();

    $this->travel(121)->minutes();
    $this->get('/up/backup')->assertServiceUnavailable();
});

it('does not call a failed or empty copy a success', function (Closure $break): void {
    fakePostgres();
    $answer = 200;
    Http::fake(['https://r2.example.com/*' => function () use (&$answer) {
        return Http::response('', $answer);
    }]);
    $answer = $break() ?? 200;

    $this->artisan('database:backup')->assertFailed();
    $this->get('/up/backup')->assertServiceUnavailable();
})->with([
    'the bucket refuses it' => fn (): int => 403,
    'there are no kills in it' => function (): void {
        fakePostgres('a table of something else');
    },
    'it is not set up' => function (): void {
        config()->set('services.backups.secret', null);
    },
]);

it('copies the database every 15 minutes once the bucket is set up', function (): void {
    $event = collect(app(Schedule::class)->events())->firstOrFail(fn (Event $event): bool => str_contains((string) $event->command, 'database:backup'));

    expect($event->expression)->toBe('*/15 * * * *')->and($event->filtersPass(app()))->toBeTrue();

    config()->set('services.backups.key', '');
    expect($event->filtersPass(app()))->toBeFalse()->and(app(BackupStore::class)->isSetUp())->toBeFalse();
});

it('restores a copy after it has saved the present state', function (): void {
    Sleep::fake();
    fakePostgres();
    Http::fake(['https://r2.example.com/*' => Http::response('an older copy'), '*' => Http::response([], 500)]);

    $this->artisan('database:restore', ['name' => 'killboard-2026-12-24-180000.dump', '--force' => true])
        ->expectsOutputToContain('accounts banned or deleted');

    $requests = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'r2.example.com'))->map(fn (array $pair): string => $pair[0]->method().' '.basename($pair[0]->url()));
    expect($requests->values()->all())->toBe(['PUT killboard-2026-12-24-181500.dump', 'GET killboard-2026-12-24-180000.dump']);
    Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === 'psql' && in_array('--single-transaction', $process->command, true));

    // The script holds the whole database in plain text.
    Process::assertRan(function (PendingProcess $process): bool {
        $script = Arr::first($process->command, fn (string $argument): bool => str_starts_with($argument, '--file='));

        return $process->command[0] === 'pg_restore' && $script !== null && ! file_exists(substr($script, 7));
    });
});

it('brings a real copy back, also when a later release has added a table', function (): void {
    $here = DB::connection()->getConfig();
    $name = 'restore_'.getmypid();
    config(['database.connections' => [
        ...config('database.connections'),
        // A connection of its own, because the one of the tests is inside a transaction.
        'outside' => [...$here, 'name' => 'outside'],
        'restored' => [...$here, 'name' => 'restored', 'database' => $name],
    ]]);
    $path = (string) tempnam(sys_get_temp_dir(), 'copy');
    DB::connection('outside')->statement("create database {$name}");

    try {
        DB::setDefaultConnection('restored');
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $kill = Kill::factory()->create();
        app(DatabaseDump::class)->write($path);

        Schema::create('made_up_badges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
        });
        Kill::factory()->create();
        app(DatabaseDump::class)->restore($path);

        expect(Kill::query()->sole()->id)->toBe($kill->id)
            ->and(Schema::hasTable('made_up_badges'))->toBeFalse()
            ->and(DB::table('pg_extension')->where('extname', 'pg_trgm')->exists())->toBeTrue()
            ->and(Schema::hasIndex('player_game_ids', ['player_id', 'environment']))->toBeTrue();

        // The numbers of new rows go on where they were, and there is nothing left to migrate.
        expect(Kill::factory()->create()->id)->toBeGreaterThan($kill->id);
        $this->artisan('migrate', ['--force' => true])->expectsOutputToContain('Nothing to migrate')->assertSuccessful();
    } finally {
        DB::setDefaultConnection($here['name']);
        DB::purge('restored');
        DB::connection('outside')->statement("drop database {$name}");
        DB::purge('outside');
        File::delete($path);
    }
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'pgsql' || (new ExecutableFinder)->find('pg_dump') === null,
    'Needs Postgres and its client programs.',
);

it('changes nothing without a yes, without a way back, or with a wrong name', function (): void {
    fakePostgres();
    Http::fake(['*' => Http::response('', 403)]);
    $question = 'Replace everything in the database with killboard-2026-12-24-180000.dump? Newer kills and accounts are gone then.';

    $this->artisan('database:restore', ['name' => '../secrets'])->assertFailed();
    $this->artisan('database:restore', ['name' => 'killboard-2026-12-24-180000.dump'])->expectsConfirmation($question, 'no')->assertFailed();
    $this->artisan('database:restore', ['name' => 'killboard-2026-12-24-180000.dump'])->expectsConfirmation($question, 'yes')->assertFailed();

    Process::assertNotRan(fn (PendingProcess $process): bool => $process->command[0] === 'psql');
});
