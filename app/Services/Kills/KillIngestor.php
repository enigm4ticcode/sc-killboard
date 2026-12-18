<?php

namespace App\Services\Kills;

use App\Enums\ReporterRole;
use App\Jobs\RefreshPlayerProfile;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\Player;
use App\Models\Ship;
use App\Models\User;
use App\Services\Board;
use App\Services\Places\PlaceNames;
use App\Services\Ships\ShipCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Turns what a Windows app reports into kills.
 *
 * The app filters too, but nothing it says is taken on trust: every rule of the board is applied here.
 * Only a ship that another player destroyed is on the board. The game credits the killer, so that is a kill whatever
 * the reason says: when a pilot self-destructs after being shot, the game names whoever shot. A ship the game credits
 * to its own owner (a self-destruct nobody caused, a crash) is nobody's kill and nobody's loss.
 *
 * The apps of several pilots see the same explosion. Their reports describe one kill when the server, the
 * vehicle and (within some minutes) the time are the same. KillMerger decides what the kill looks like then, and
 * the kill counts only once the killer's app and the victim's app have both sent it, from two accounts: one account
 * alone can say anything. Nobody has to do anything for that.
 */
class KillIngestor
{
    private const LOCK_SECONDS = 30;

    private const LOCK_WAIT_SECONDS = 5;

    private const CLOCK_SKEW_MINUTES = 5;

    /** The way to the site takes a moment too. */
    private const UNNOTICED_SECONDS = 60;

    private const DATE_FORMAT = 'Y-m-d\TH:i:s.v\Z';

    public function __construct(
        private readonly Pilots $pilots,
        private readonly ShipCatalog $ships,
        private readonly PlaceNames $places,
        private readonly KillMerger $merger,
        private readonly DailyLimit $limit,
        private readonly Board $board,
    ) {}

    /**
     * @param  array<string, mixed>  $report  the validated body of POST /kills (KillReportRequest)
     * @return list<array{key: string, status: string, kill_url: string|null, message: string|null}>
     *
     * @throws PilotNameTaken
     */
    public function ingest(User $user, array $report): array
    {
        $environment = $report['environment'];
        $gameId = $report['pilot']['game_id'];

        $pilot = $this->pilots->claim($user, $report['pilot']['name']);
        $pilotsWithChangedLosses = $this->pilots->learn($environment, $gameId, $pilot, confirmed: true);

        $number = $this->pilots->number($environment, $gameId);
        $isTheirs = $number?->player_id === $pilot->id;

        $reporter = new Reporter(
            user: $user,
            pilot: $pilot,
            gameId: $isTheirs ? $gameId : null,
            knownSince: $isTheirs ? $number->confirmed_at : null,
            environment: $environment,
            gameVersion: $report['game_version'] ?? null,
            appVersion: $report['app_version'],
        );

        $reported = KillReport::query()
            ->where('user_id', $user->id)
            ->whereIn('key', array_column($report['kills'], 'key'))
            ->pluck('kill_id', 'key');

        $results = [];
        $stored = 0;
        $playerIds = [$pilot->id];
        $kills = [];

        try {
            foreach (self::onTime($report['kills'], $report['sent_at'] ?? null) as $item) {
                if ($reported->has($item['key'])) {
                    $results[] = $this->result($item, 'duplicate', $reported->get($item['key']));

                    continue;
                }

                $refusal = $this->refusal($reporter, $item);

                if ($refusal !== null) {
                    $results[] = $this->result($item, 'ignored', message: $refusal);

                    continue;
                }

                [$kill, $status, $changedWithIt] = $this->record($reporter, $item);

                $stored += $status === 'duplicate' ? 0 : 1;
                array_push($playerIds, $kill->killer_id, $kill->victim_id);
                array_push($kills, $kill, ...$changedWithIt);
                $results[] = $this->result($item, $status, $kill->id);
            }
        } finally {
            // Kills recorded before a failure are saved, so the pages have to learn about them even then. Trouble
            // here is logged but not the app's business: its kills are safe.
            rescue(function () use ($user, $pilotsWithChangedLosses, $stored, $playerIds, $kills): void {
                if ($pilotsWithChangedLosses !== [] || $stored > 0) {
                    // Those pilots too: a number that became known puts the reporting pilot's name on ships they lost
                    // earlier, and takes those ships off the page of whoever they were listed under.
                    $this->board->refresh($kills, $pilotsWithChangedLosses);
                }

                $this->limit->count($user, $stored);
                $this->refreshProfiles($user, array_unique(array_filter($playerIds)));
            });
        }

        return $results;
    }

    /**
     * Why a destroyed ship does not belong on the board, or null when it does.
     *
     * @param  array<string, mixed>  $item
     */
    private function refusal(Reporter $reporter, array $item): ?string
    {
        $killer = $item['killer'];
        $destroyedAt = self::destroyedAt($item);

        return match (true) {
            $item['owner_id'] === '0' => 'This ship belonged to nobody.',
            $killer['game_id'] === '0',
            $killer['game_id'] !== $reporter->gameId && NpcNames::matches($killer['name']) => 'The killer was not a player.',
            $killer['game_id'] === $item['owner_id'] => 'Nobody else destroyed this ship, so it is not on the board.',
            $destroyedAt->isBefore(now()->subDays(config('killboard.ingest.max_age_days'))) => 'This happened too long ago.',
            $destroyedAt->isAfter(now()->addMinutes(self::CLOCK_SKEW_MINUTES)) => 'The time of this kill is in the future. Check the clock of this PC.',
            default => null,
        };
    }

    /**
     * Only one request at a time works on a vehicle. Without the lock two requests could both find no kill
     * and create two, so when the lock is not to be had the app is told to try again a little later.
     *
     * @param  array<string, mixed>  $item
     * @return array{Kill, string, list<Kill>} the kill, "recorded", "confirmed" or "duplicate", and what changed with
     *                                         it: the kill as it was before this report, because another report can
     *                                         move it to another pilot or place, and other kills of its killer that
     *                                         count or no longer count because of it (Standings)
     */
    private function record(Reporter $reporter, array $item): array
    {
        try {
            $lock = Cache::lock("kill:{$reporter->environment}:{$item['vehicle_id']}", self::LOCK_SECONDS);
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (Throwable $exception) {
            report($exception);

            throw new ServiceUnavailableHttpException(10, 'The killboard is busy. The app will try again.', $exception);
        }

        try {
            return $this->recordAlone($reporter, $item);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{Kill, string, list<Kill>}
     */
    private function recordAlone(Reporter $reporter, array $item): array
    {
        // Pilots, ships and place names are stored before the transaction: two transactions that create the same ones
        // in a different order would wait for each other forever.
        $role = $reporter->roleIn($item['owner_id'], $item['killer']['game_id']);
        $killer = $this->killer($reporter, $role, $item);
        $ship = $this->ships->forClassName($item['vehicle_class']);

        if ($role === ReporterRole::Killer && isset($item['pilot_ship_class'])) {
            $this->ships->forClassName($item['pilot_ship_class']);
        }

        $this->places->learn($reporter->user, $item['place'] ?? null);

        return DB::transaction(function () use ($reporter, $role, $item, $killer, $ship): array {
            $kill = $this->find($reporter->environment, $item);
            $status = 'confirmed';

            if ($kill === null) {
                $kill = $this->create($reporter, $item, $killer, $ship);
                $status = 'recorded';
            } elseif ($kill->reports()->where('user_id', $reporter->user->id)->exists()) {
                return [$kill, 'duplicate', []];
            }

            $before = clone $kill;

            $kill->reports()->create([
                'user_id' => $reporter->user->id,
                'role' => $role,
                'key' => $item['key'],
                'killer_id' => $killer->id,
                'victim_game_id' => $item['owner_id'],
                'is_trusted' => $role !== ReporterRole::Witness && $reporter->wasKnownBefore($kill->created_at->toImmutable()),
                'payload' => [
                    ...Arr::only($item, ['destroyed_at', 'vehicle_class', 'reason', 'pilot_ship_class', 'place']),
                    'app_version' => $reporter->appVersion,
                    'game_version' => $reporter->gameVersion,
                ],
            ]);

            return [$kill, $status, [$before, ...$this->merger->merge($kill)]];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function killer(Reporter $reporter, ReporterRole $role, array $item): Player
    {
        if ($role === ReporterRole::Killer) {
            return $reporter->pilot;
        }

        $killer = $this->pilots->findOrCreate($item['killer']['name']);
        $this->pilots->learn($reporter->environment, $item['killer']['game_id'], $killer, confirmed: false);

        return $killer;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function find(string $environment, array $item): ?Kill
    {
        $destroyedAt = self::destroyedAt($item);
        $minutes = config('killboard.ingest.merge_minutes');

        return Kill::query()
            ->where('environment', $environment)
            ->where('vehicle_id', $item['vehicle_id'])
            ->whereBetween('destroyed_at', [$destroyedAt->subMinutes($minutes), $destroyedAt->addMinutes($minutes)])
            ->oldest('destroyed_at')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function create(Reporter $reporter, array $item, Player $killer, Ship $ship): Kill
    {
        return Kill::query()->create([
            'environment' => $reporter->environment,
            'vehicle_id' => $item['vehicle_id'],
            'destroyed_at' => self::destroyedAt($item),
            'ship_id' => $ship->id,
            'killer_id' => $killer->id,
            'victim_game_id' => $item['owner_id'],
            'reason' => $item['reason'],
            'reports_count' => 1,
        ]);
    }

    /**
     * Looked up in the background, and not without end: a report can name anybody.
     *
     * @param  array<int, int>  $playerIds
     */
    private function refreshProfiles(User $user, array $playerIds): void
    {
        $perDay = (int) config('killboard.rsi.lookups_per_day');

        Player::query()
            ->whereKey($playerIds)
            ->whereNull('removed_key')
            ->where(function ($query): void {
                $query->whereNull('profile_checked_at')
                    ->orWhere('profile_checked_at', '<', now()->subDays(config('killboard.rsi.refresh_profile_days')));
            })
            ->get()
            ->each(fn (Player $player) => RateLimiter::attempt(
                "profiles:{$user->id}", $perDay, fn () => RefreshPlayerProfile::dispatch($player), 86400,
            ));
    }

    /**
     * The game writes the time of the PC. When that clock is wrong, the kills are moved by as much: otherwise the
     * reports of two pilots about one explosion would not meet.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function onTime(array $items, ?string $sentAt): array
    {
        $wrongBy = $sentAt === null ? 0.0 : self::time($sentAt)->diffInMilliseconds(now());

        if (abs($wrongBy) < self::UNNOTICED_SECONDS * 1000) {
            return $items;
        }

        return array_map(fn (array $item): array => [
            ...$item,
            'destroyed_at' => self::destroyedAt($item)->addMilliseconds((int) round($wrongBy))->format(self::DATE_FORMAT),
        ], $items);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function destroyedAt(array $item): CarbonImmutable
    {
        return self::time($item['destroyed_at']);
    }

    private static function time(string $text): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat(self::DATE_FORMAT, $text, 'UTC');
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{key: string, status: string, kill_url: string|null, message: string|null}
     */
    private function result(array $item, string $status, ?int $killId = null, ?string $message = null): array
    {
        return [
            'key' => $item['key'],
            'status' => $status,
            'kill_url' => $killId === null ? null : route('kills.show', $killId),
            'message' => $message,
        ];
    }
}
