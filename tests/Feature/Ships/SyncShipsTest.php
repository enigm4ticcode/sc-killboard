<?php

use App\Enums\ShipKind;
use App\Jobs\FetchShipImage;
use App\Jobs\SyncShip;
use App\Models\Ship;
use App\Models\ShipImage;
use Database\Seeders\ShipSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function apiShip(string $className, array $changes = []): array
{
    return [
        'class_name' => $className,
        'name' => 'Asgard',
        'manufacturer' => ['code' => 'ANVL', 'name' => 'Anvil Aerospace'],
        'sizes' => ['length' => 36, 'beam' => 27.5, 'height' => 9],
        'is_spaceship' => true, 'is_gravlev' => false, 'is_vehicle' => false, 'is_power_suit' => false,
        'images' => [[
            'original_url' => 'https://media.starcitizen.tools/1/12/Asgard.jpg?abc',
            'thumbnail_url' => 'https://media.starcitizen.tools/thumb/1/12/Asgard.jpg/640px-Asgard.jpg.webp?abc',
            'original_width' => 3840,
        ]],
        ...$changes,
    ];
}

/**
 * @param  list<array<string, mixed>>  $ships
 */
function shipPage(array $ships, int $lastPage = 1): mixed
{
    return Http::response(['data' => $ships, 'meta' => ['last_page' => $lastPage]]);
}

it('leaves the code of the maker out of a ship name', function (string $name, string $stored) {
    Http::fake(['api.star-citizen.wiki/*' => shipPage([apiShip('MISC_Freelancer', [
        'name' => $name, 'manufacturer' => ['code' => 'MISC', 'name' => 'Musashi Industrial and Starflight Concern'],
    ])])]);

    $this->artisan('ships:sync')->assertSuccessful();

    expect(Ship::query()->sole()->name)->toBe($stored);
})->with([
    ['MISC Freelancer', 'Freelancer'],
    ['Freelancer', 'Freelancer'],
    ['The MISC Freelancer', 'The MISC Freelancer'],
]);

it('fills an empty table from every page of the list', function () {
    Http::fake([
        'api.star-citizen.wiki/*number%5D=1' => shipPage([apiShip('ANVL_Asgard')], 2),
        'api.star-citizen.wiki/*number%5D=2' => shipPage([
            apiShip('ANVL_Asgard_Collector_Military', ['name' => 'Asgard War', 'images' => []]),
            apiShip('ARGO_ATLS', ['is_spaceship' => false, 'is_vehicle' => true, 'is_power_suit' => true]),
            apiShip('GRIN_ROC', ['is_spaceship' => false, 'is_vehicle' => true]),
            apiShip('CNOU_HoverQuad', ['is_spaceship' => false, 'is_gravlev' => true]),
        ], 2),
    ]);

    $this->artisan('ships:sync')->assertSuccessful();

    $asgard = Ship::query()->firstWhere('class_name', 'ANVL_Asgard');
    expect(Ship::query()->count())->toBe(5)
        ->and($asgard->only('name', 'manufacturer_code', 'manufacturer_name', 'kind', 'length', 'beam', 'image_source_url'))->toBe([
            'name' => 'Asgard', 'manufacturer_code' => 'ANVL', 'manufacturer_name' => 'Anvil Aerospace', 'kind' => ShipKind::Ship,
            'length' => 36.0, 'beam' => 27.5,
            'image_source_url' => 'https://media.starcitizen.tools/thumb/1/12/Asgard.jpg/1280px-Asgard.jpg.webp?abc',
        ])
        ->and(Ship::query()->firstWhere('name', 'Asgard War')->base_ship_id)->toBe($asgard->id)
        ->and(Ship::query()->firstWhere('class_name', 'ARGO_ATLS')->kind)->toBe(ShipKind::Suit)
        ->and(Ship::query()->firstWhere('class_name', 'GRIN_ROC')->kind)->toBe(ShipKind::Ground)
        ->and(Ship::query()->firstWhere('class_name', 'CNOU_HoverQuad')->kind)->toBe(ShipKind::Gravlev);

    Queue::assertPushedTimes(FetchShipImage::class, 5);
    Queue::assertNotPushed(SyncShip::class);
    Http::assertSent(fn ($request): bool => $request->hasHeader('User-Agent', config('killboard.user_agent')));
    Sleep::assertSleptTimes(1);
});

it('recognises ships the seeder added, whatever their case', function () {
    $this->seed(ShipSeeder::class);
    $this->seed(ShipSeeder::class);
    $count = Ship::query()->count();
    Http::fake(['api.star-citizen.wiki/*' => shipPage([apiShip('anvl_asgard', ['name' => 'Asgard II'])])]);

    $this->artisan('ships:sync')->assertSuccessful();

    expect($count)->toBeGreaterThan(300)
        ->and(Ship::query()->count())->toBe($count)
        ->and(Ship::query()->firstWhere('class_name', 'ANVL_Asgard')->name)->toBe('Asgard II');
});

it('keeps what it knows when the answer is thin', function () {
    $ship = Ship::factory()->create(['class_name' => 'ANVL_Asgard', 'name' => 'Asgard', 'kind' => ShipKind::Ground, 'length' => 30, 'image_source_url' => 'https://media.starcitizen.tools/a.jpg', 'image_hash' => 'x', 'image_checked_at' => now()]);
    Http::fake(['api.star-citizen.wiki/*' => shipPage([
        ['class_name' => 'ANVL_Asgard', 'name' => ' ', 'manufacturer' => null, 'sizes' => ['length' => 0], 'images' => 'none'],
        ['name' => 'No class name'],
        'not even a ship',
        apiShip('TEST_LongName', ['name' => str_repeat('x', 200)]),
    ])]);

    $this->artisan('ships:sync')->assertSuccessful();

    $now = $ship->fresh();
    expect($now->only('name', 'manufacturer_name', 'kind', 'length', 'image_source_url', 'image_hash'))
        ->toBe($ship->only('name', 'manufacturer_name', 'kind', 'length', 'image_source_url', 'image_hash'))
        ->and($now->image_checked_at)->not->toBeNull()
        ->and(Ship::query()->firstWhere('class_name', 'TEST_LongName')->name)->toBe('Long Name');
});

it('survives a list that breaks half-way', function (mixed $secondPage) {
    $kept = Ship::factory()->create(['class_name' => 'TEST_Kept', 'name' => 'Kept']);
    Http::fake([
        '*number%5D=1' => shipPage([apiShip('ANVL_Asgard')], 3),
        '*number%5D=2' => $secondPage,
    ]);

    $this->artisan('ships:sync')->assertFailed();

    expect($kept->fresh()->name)->toBe('Kept')
        ->and(Ship::query()->where('class_name', 'ANVL_Asgard')->exists())->toBeTrue();
    Queue::assertPushed(FetchShipImage::class, fn (FetchShipImage $job): bool => $job->ship->class_name === 'ANVL_Asgard');
})->with([
    'server error' => fn () => Http::response('', 500),
    'other format' => fn () => Http::response('<html>maintenance</html>'),
    'no connection' => fn () => Http::failedConnection(),
]);

it('fetches a picture when it is new, changed or due for another try', function (array $ship, bool $fetched) {
    Ship::factory()->create(['class_name' => 'ANVL_Asgard', ...$ship]);
    ShipImage::query()->create(['hash' => 'stored', 'size' => 'small', 'width' => 1, 'height' => 1, 'contents' => '']);
    Http::fake(['api.star-citizen.wiki/*' => shipPage([apiShip('ANVL_Asgard')])]);

    $this->artisan('ships:sync')->assertSuccessful();

    Queue::assertPushedTimes(FetchShipImage::class, $fetched ? 1 : 0);
})->with(function () {
    $same = 'https://media.starcitizen.tools/thumb/1/12/Asgard.jpg/1280px-Asgard.jpg.webp?abc';

    return [
        'never looked' => [['image_source_url' => $same], true],
        'has the current one' => [['image_source_url' => $same, 'image_hash' => 'stored', 'image_checked_at' => '2026-01-01'], false],
        'lost with a backup' => [['image_source_url' => $same, 'image_hash' => 'gone', 'image_checked_at' => now()], true],
        'changed' => [['image_source_url' => 'https://media.starcitizen.tools/old.jpg', 'image_hash' => 'stored', 'image_checked_at' => now()], true],
        'none found just now' => [['image_source_url' => $same, 'image_checked_at' => now()], false],
        'none found days ago' => [['image_source_url' => $same, 'image_checked_at' => '2026-01-01'], true],
    ];
});

it('asks again for ships the list does not have', function () {
    $stub = Ship::factory()->create(['details_synced_at' => null]);
    Http::fake(['api.star-citizen.wiki/*' => shipPage([])]);

    $this->artisan('ships:sync')->assertSuccessful();

    Queue::assertPushed(SyncShip::class, fn (SyncShip $job): bool => $job->ship->is($stub));
    Queue::assertNotPushed(FetchShipImage::class);
});

it('deletes pictures no ship shows any more', function () {
    Ship::factory()->create(['image_hash' => 'used', 'image_checked_at' => now()]);
    foreach (['used' => 30, 'old' => 30, 'fresh' => 0] as $hash => $days) {
        $image = new ShipImage(['hash' => $hash, 'size' => 'small', 'width' => 1, 'height' => 1, 'contents' => '']);
        $image->created_at = now()->subDays($days);
        $image->save();
    }
    Http::fake(['api.star-citizen.wiki/*' => shipPage([])]);

    $this->artisan('ships:sync')->assertSuccessful();

    expect(ShipImage::query()->pluck('hash')->all())->toEqualCanonicalizing(['used', 'fresh']);
});

it('fills in a new ship the list leaves out', function () {
    $base = Ship::factory()->create(['class_name' => 'AEGS_Gladius']);
    $stub = Ship::factory()->create(['class_name' => 'AEGS_Gladius_Dunlevy', 'name' => 'Stub', 'length' => null, 'details_synced_at' => null]);
    Http::fake(['api.star-citizen.wiki/api/v3/vehicles/AEGS_Gladius_Dunlevy' => Http::response(['data' => apiShip('AEGS_Gladius_Dunlevy', ['name' => 'Gladius Dunlevy'])])]);

    app()->call([new SyncShip($stub), 'handle']);

    expect($stub->fresh()->only('name', 'length', 'base_ship_id'))->toBe(['name' => 'Gladius Dunlevy', 'length' => 36.0, 'base_ship_id' => $base->id])
        ->and($stub->fresh()->details_synced_at)->not->toBeNull();
    Queue::assertPushed(FetchShipImage::class, fn (FetchShipImage $job): bool => $job->ship->image_source_url !== null);
});

it('leaves a ship the API does not know for the next day', function (mixed $answer) {
    $stub = Ship::factory()->create(['class_name' => 'TEST_New', 'name' => 'New', 'details_synced_at' => null]);
    Http::fake(['api.star-citizen.wiki/*' => $answer]);

    app()->call([new SyncShip($stub), 'handle']);

    expect($stub->fresh()->details_synced_at)->toBeNull()->and($stub->fresh()->name)->toBe('New');
    Queue::assertPushed(FetchShipImage::class);
})->with([
    'not found' => fn () => Http::response(['message' => 'No query results'], 404),
    'another ship' => fn () => Http::response(['data' => apiShip('TEST_Other')]),
]);

it('tries again when the API is down', function () {
    $stub = Ship::factory()->create(['details_synced_at' => null]);
    Http::fake(['api.star-citizen.wiki/*' => Http::response('', 503)]);

    expect(fn () => app()->call([new SyncShip($stub), 'handle']))->toThrow(RequestException::class);
    Queue::assertNotPushed(FetchShipImage::class);
});

it('runs every day, and soon after the first start', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => str_contains((string) $event->command, 'ships:sync'));
    $due = fn (): array => $events->filter(fn (Event $event): bool => $event->filtersPass(app()))->map->expression->values()->all();

    expect($due())->toBe(['30 5 * * *', '*/15 * * * *']);

    Ship::factory()->create();
    expect($due())->toBe(['30 5 * * *']);
});
