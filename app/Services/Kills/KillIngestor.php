<?php

namespace App\Services\Kills;

use App\Enums\AuditAction;
use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Jobs\RefreshPlayerProfile;
use App\Models\Kill;
use App\Models\KillReport;
use App\Models\Player;
use App\Models\Ship;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Board;
use App\Services\Discord\KillAnnouncer;
use App\Services\Places\PlaceNames;
use App\Services\Ships\ShipCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Turns what a Windows app reports into kills.
 *
 * The app filters too, but nothing it says is taken on trust: every rule of the board is applied here.
 * Only a ship that another player destroyed is on the board. The game credits the killer, so that is a kill whatever
 * the reason says: when a pilot self-destructs after being shot, the game names whoever shot. A ship the game credits
 * to its own owner (a self-destruct nobody caused, a crash) is nobody's kill and nobody's loss. Neither is a ship the
 * game removes itself, such as the wreck of a salvage contract, which it credits to whoever held the contract.
 *
 * Nor is a ship that blew up just after the pilot the game credits let go of its controls: they boarded it and blew it
 * up, or crashed it. Only that pilot's own app can know, and it says so with "at_controls". The apps of the owner and
 * of bystanders report the same explosion as a kill, so it is stored all the same, with a standing that keeps it off
 * the board (KillStanding::AtControls), and every app that reports it hears that it is not on the board. What an app
 * says about the controls is stored with its report like everything else, and KillMerger decides from the stored
 * reports whether it is believed: a request made by hand can say it about any ship.
 *
 * The apps of several pilots see the same explosion. Their reports describe one kill when the server, the
 * vehicle and (within some minutes) the time are the same. KillMerger decides what the kill looks like then, and
 * the kill is confirmed only once the killer's app and the victim's app have both sent it, from two accounts: one
 * account alone can say anything. Nobody has to do anything for that.
 */
class KillIngestor
{
    private const LOCK_SECONDS = 30;

    private const LOCK_WAIT_SECONDS = 5;

    private const CLOCK_SKEW_MINUTES = 5;

    /** The way to the site takes a moment too. */
    private const UNNOTICED_SECONDS = 60;

    /** The reason the game gives when it removes a ship itself. */
    private const REMOVED_BY_THE_GAME = 'GameRules';

    /** The end of the class names of the wrecks the game puts out for salvage contracts, and removes afterwards. */
    private const SALVAGE_WRECK = '_Unmanned_Salvage';

    private const DATE_FORMAT = 'Y-m-d\TH:i:s.v\Z';

    public function __construct(
        private readonly Pilots $pilots,
        private readonly ShipCatalog $ships,
        private readonly PlaceNames $places,
        private readonly KillMerger $merger,
        private readonly DailyLimit $limit,
        private readonly Board $board,
        private readonly KillAnnouncer $announcer,
        private readonly Protections $protections,
        private readonly Bans $bans,
        private readonly AuditLog $log,
    ) {}

    /**
     * @param  array<string, mixed>  $report  the validated body of POST /kills (KillReportRequest)
     * @return list<array{key: string, status: string, kill_url: string|null, message: string|null}>
     *
     * @throws PilotNameTaken|ReporterBanned
     */
    public function ingest(User $user, array $report): array
    {
        $environment = $report['environment'];
        $gameId = $report['pilot']['game_id'];
        $name = $report['pilot']['name'];
        $bans = $this->bans->behind($user, $environment, $name, $gameId);

        // Before anything is learned from the report.
        if (($current = $bans->current()) !== null) {
            throw new ReporterBanned($current);
        }

        if ($bans->takesTheName()) {
            throw PilotNameTaken::byAnother($bans->pilot);
        }

        $pilot = $this->pilots->claim($user, $name);
        $known = $this->pilots->number($environment, $gameId);
        $hadTheNumber = $known?->player_id === $pilot->id && $known->confirmed_at !== null;

        if ($bans->takesTheNumber() && ! $hadTheNumber) {
            throw PilotNameTaken::byNumber($pilot->name);
        }

        $pilotsWithChangedLosses = $this->pilots->learn($environment, $gameId, $pilot, confirmed: true);

        $number = $this->pilots->number($environment, $gameId);
        $isTheirs = $number?->player_id === $pilot->id;

        // Stored as a bystander's, their kills could never be confirmed, and nobody would tell them. Showing whose
        // pilot it is on the RSI profile gives them the number (Pilots::mayReplace), and the app keeps the kills
        // until then. Somebody who has shown that already met another who has too: that is for the owner to sort out.
        if (! $isTheirs && $pilot->verified_at === null) {
            throw PilotNameTaken::byNumber($pilot->name);
        }

        if (! $isTheirs) {
            Log::warning("{$pilot->name} reports with the game number of {$number?->player->name} on {$environment}. Both are verified, so their kills stay unconfirmed until one is released (pilots:release).");
        }

        if ($isTheirs && ! $hadTheNumber && ($bannedAccount = $bans->bannedAccountWithTheNumber()) !== null) {
            $this->log->record(AuditAction::PilotFromBanned, $user->id, ['banned' => $bannedAccount]);
        }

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
            ->with('kill:id,standing,environment,vehicle_id')
            ->get()
            ->keyBy('key');

        $results = [];
        $stored = 0;
        $playerIds = [$pilot->id];
        $kills = [];
        $new = [];
        $news = [];

        try {
            foreach (self::onTime($report['kills'], $report['sent_at'] ?? null) as $item) {
                $earlier = $reported->get($item['key']);

                if ($earlier !== null && ! self::addsTheControls($earlier->kill, $environment, $item)) {
                    $results[] = $this->answer($item, 'duplicate', $earlier->kill);

                    continue;
                }

                $refusal = $bans->cover(self::destroyedAt($item))
                    ? __('site.report.during_ban')
                    : $this->refusal($reporter, $item);

                if ($refusal !== null) {
                    $results[] = $this->result($item, 'ignored', message: $refusal);

                    continue;
                }

                [$kill, $status, $shownDifferently] = $this->record($reporter, $item, $earlier?->kill_id);

                $stored += $status === 'duplicate' ? 0 : 1;
                array_push($playerIds, $kill->killer_id, $kill->victim_id);
                $results[] = $this->answer($item, $status, $kill);
                array_push($kills, ...$shownDifferently);

                if ($status !== 'duplicate') {
                    $new[] = $kill->id;
                }

                if ($status !== 'duplicate' && $this->isTheirNewKill($reporter, $item, $kill)) {
                    $news[] = $kill->id;
                }
            }
        } finally {
            // Kills recorded before a failure are saved, so the pages have to learn about them even then. Trouble
            // here is logged but not the app's business: its kills are safe.
            rescue(function () use ($user, $pilotsWithChangedLosses, $stored, $playerIds, $kills): void {
                if ($pilotsWithChangedLosses !== [] || $kills !== []) {
                    // Those pilots too: a number that became known puts the reporting pilot's name on ships they lost
                    // earlier, and takes those ships off the page of whoever they were listed under.
                    $this->board->refresh($kills, $pilotsWithChangedLosses);
                }

                $this->limit->count($user, $stored);
                $this->refreshProfiles($user, array_unique(array_filter($playerIds)));
            });
            rescue(fn () => $this->announcer->announce($user, $this->protections->keepBack($user, $new, $news)));
        }

        return $this->withAddresses($results);
    }

    /**
     * The answers with the addresses of the kills. One that is on no page now gets none: its pilot is banned, and it
     * is there again when the ban is over. Whoever reported it did nothing wrong, and it counts for them as reported.
     *
     * One that appears later (Protections) is "held", without a reason: the app shows nothing of it and asks again.
     *
     * @param  list<array{key: string, status: string, kill: int|null, message: string|null}>  $results
     * @return list<array{key: string, status: string, kill_url: string|null, message: string|null}>
     */
    private function withAddresses(array $results): array
    {
        $ids = array_values(array_unique(array_filter(array_column($results, 'kill'))));
        // In this order: a kill whose time comes in between is on the board by then.
        $held = $this->protections->heldOf($ids);
        $shown = $ids === [] ? [] : Kill::query()->onTheBoard()->whereKey($ids)->pluck('id')->all();

        return array_map(fn (array $result): array => [
            'key' => $result['key'],
            'status' => in_array($result['kill'], $held, true) ? 'held' : $result['status'],
            'kill_url' => in_array($result['kill'], array_diff($shown, $held), true) ? route('kills.show', $result['kill']) : null,
            'message' => $result['message'],
        ], $results);
    }

    /**
     * Whether this report is the pilot's own app telling of a kill of theirs that is on the board, for the channels in
     * Discord they have chosen. Nothing else about the kill matters there: a channel that left some out would say why.
     *
     * @param  array<string, mixed>  $item
     */
    private function isTheirNewKill(Reporter $reporter, array $item, Kill $kill): bool
    {
        return $kill->standing !== KillStanding::AtControls
            && $reporter->roleIn($item['owner_id'], $item['killer']['game_id']) === ReporterRole::Killer
            && KillAnnouncer::isNews($kill, $reporter->pilot);
    }

    /**
     * Why a destroyed ship does not belong on the board, in the language of the app that reports it, or null when it does.
     *
     * @param  array<string, mixed>  $item
     */
    private function refusal(Reporter $reporter, array $item): ?string
    {
        $killer = $item['killer'];
        $destroyedAt = self::destroyedAt($item);

        return match (true) {
            $item['reason'] === self::REMOVED_BY_THE_GAME,
            str_ends_with($item['vehicle_class'], self::SALVAGE_WRECK) => __('site.report.removed_by_game'),
            $item['owner_id'] === '0' => __('site.report.nobodys_ship'),
            $killer['game_id'] === '0',
            $killer['game_id'] !== $reporter->gameId && NpcNames::matches($killer['name']) => __('site.report.not_a_player'),
            $killer['game_id'] === $item['owner_id'] => __('site.report.nobody_else'),
            $destroyedAt->isBefore(now()->subDays(config('killboard.ingest.max_age_days'))) => __('site.report.too_old'),
            $destroyedAt->isAfter(now()->addMinutes(self::CLOCK_SKEW_MINUTES)) => __('site.report.in_the_future'),
            default => null,
        };
    }

    /**
     * Only one request at a time works on a vehicle. Without the lock two requests could both find no kill
     * and create two, so when the lock is not to be had the app is told to try again a little later.
     *
     * @param  array<string, mixed>  $item
     * @param  int|null  $reportedAs  the kill this account has reported under the same key before
     * @return array{Kill, string, list<Kill>} the kill, "recorded", "confirmed" or "duplicate", and the kills whose
     *                                         pages changed with this report (shownDifferently)
     */
    private function record(Reporter $reporter, array $item, ?int $reportedAs): array
    {
        try {
            $lock = Cache::lock("kill:{$reporter->environment}:{$item['vehicle_id']}", self::LOCK_SECONDS);
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (Throwable $exception) {
            report($exception);

            throw new ServiceUnavailableHttpException(10, 'The killboard is busy. The app will try again.', $exception);
        }

        try {
            return $this->recordAlone($reporter, $item, $reportedAs);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{Kill, string, list<Kill>}
     */
    private function recordAlone(Reporter $reporter, array $item, ?int $reportedAs): array
    {
        // Pilots, ships and place names are stored before the transaction: two transactions that create the same ones
        // in a different order would wait for each other forever.
        $role = $reporter->roleIn($item['owner_id'], $item['killer']['game_id']);
        // Taken from the pilot the report credits, and from nobody else: no other PC has the line it comes from.
        // Whether that pilot is the one the kill is credited to is for KillMerger to say.
        $wasAtControls = $role === ReporterRole::Killer && self::saysAtControls($item);
        $killer = $this->killer($reporter, $role, $item);
        $ship = $this->ships->forClassName($item['vehicle_class']);

        if ($role === ReporterRole::Killer && isset($item['pilot_ship_class'])) {
            $this->ships->forClassName($item['pilot_ship_class']);
        }

        $this->places->learn($reporter->user, $item['place'] ?? null);

        return DB::transaction(function () use ($reporter, $role, $wasAtControls, $item, $killer, $ship, $reportedAs): array {
            // A key this account has sent before leads to the kill of that report. Looked for by its time, the kill
            // is missed when the clock of the PC was put right in between, and the explosion would be stored twice.
            $kill = $reportedAs === null ? $this->find($reporter->environment, $item) : Kill::query()->find($reportedAs);
            $theirs = $kill?->reports()->where('user_id', $reporter->user->id)->first();
            $before = $kill === null ? null : clone $kill;
            $status = 'confirmed';

            if ($kill === null) {
                $kill = $this->create($reporter, $item, $killer, $ship);
                $status = 'recorded';
            } elseif ($theirs !== null) {
                // An account has one report about a kill, so this one is not stored. What it says about the controls
                // is added to the one that is, when that one too came from the pilot it credits: the order in which
                // reports arrive must not matter, and a kill is made from its stored reports alone.
                if (! $wasAtControls || $theirs->role !== ReporterRole::Killer || ($theirs->payload['at_controls'] ?? false) === true) {
                    return [$kill, 'duplicate', []];
                }

                $theirs->update(['payload' => [...$theirs->payload, 'at_controls' => true]]);

                return [$kill, 'duplicate', self::shownDifferently($kill, $before, $this->merger->merge($kill))];
            }

            $kill->reports()->create([
                'user_id' => $reporter->user->id,
                'role' => $role,
                'key' => $item['key'],
                'killer_id' => $killer->id,
                'victim_game_id' => $item['owner_id'],
                'is_trusted' => $role !== ReporterRole::Witness && $reporter->wasKnownBefore($kill->created_at->toImmutable()),
                'payload' => [
                    ...Arr::only($item, ['destroyed_at', 'vehicle_class', 'reason', 'pilot_ship_class', 'place']),
                    ...($wasAtControls ? ['at_controls' => true] : []),
                    'app_version' => $reporter->appVersion,
                    'game_version' => $reporter->gameVersion,
                ],
            ]);

            return [$kill, $status, self::shownDifferently($kill, $before, $this->merger->merge($kill))];
        }, 3);
    }

    /**
     * The kills whose pages changed with a report: the kill as it is and as it was before, because a report can move
     * it to another pilot or place, take it off the board or bring it back, and the other kills of its killer that are
     * suspicious or no longer suspicious because of it.
     *
     * A kill that is off the board, and was not on it before either, is on no page and never was. The board is not
     * told of it: one account alone can report any number of ships it made up as blown up from their own controls,
     * and each of them would make the next visitors wait for pages on which nothing changed.
     *
     * @param  Kill|null  $before  the kill as it was, or null when this report is the first about it
     * @param  list<Kill>  $changedWithIt  what the merge of its reports changed besides (Standings)
     * @return list<Kill>
     */
    private static function shownDifferently(Kill $kill, ?Kill $before, array $changedWithIt): array
    {
        $isOnTheBoard = $kill->standing !== KillStanding::AtControls;
        $wasOnTheBoard = $before !== null && $before->standing !== KillStanding::AtControls;

        if (! $isOnTheBoard && ! $wasOnTheBoard) {
            return $changedWithIt;
        }

        return $before === null ? [$kill, ...$changedWithIt] : [$kill, $before, ...$changedWithIt];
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
     */
    private static function saysAtControls(array $item): bool
    {
        return (bool) ($item['at_controls'] ?? false);
    }

    /**
     * Whether a report under a key the account has sent before is looked at again. Such a report is answered from
     * what is stored, with one exception: it says "at_controls" now. An app that has learned of that sends once more
     * what an older version of it reported as a kill.
     *
     * @param  Kill  $reported  the kill the earlier report belongs to
     * @param  array<string, mixed>  $item
     */
    private static function addsTheControls(Kill $reported, string $environment, array $item): bool
    {
        // The same ship on the same server, because that is what the lock of record() is held for.
        return self::saysAtControls($item) && $reported->environment === $environment && $reported->vehicle_id === $item['vehicle_id'];
    }

    /**
     * What an app hears about a kill that is stored: never that it is suspicious, which its page says to everybody.
     * One that is kept off the board has no page, so the app gets no address for it, and an answer it shows as "not
     * counted" and never asks about again.
     *
     * @param  array<string, mixed>  $item
     * @return array{key: string, status: string, kill: int|null, message: string|null}
     */
    private function answer(array $item, string $status, Kill $kill): array
    {
        return $kill->standing === KillStanding::AtControls
            ? $this->result($item, 'ignored', message: __('site.report.at_controls'))
            : $this->result($item, $status, $kill->id);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{key: string, status: string, kill: int|null, message: string|null}
     */
    private function result(array $item, string $status, ?int $killId = null, ?string $message = null): array
    {
        return [
            'key' => $item['key'],
            'status' => $status,
            'kill' => $killId,
            'message' => $message,
        ];
    }
}
