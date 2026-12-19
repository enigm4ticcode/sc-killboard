<?php

namespace App\Services;

use App\Enums\KillStanding;
use App\Enums\ShipKind;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Services\Places\PlaceCatalog;
use App\Services\Places\PlaceText;
use App\Support\Present;
use App\Support\Spelling;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Everything the public pages read. Answers are plain arrays in the shapes of App\Support\Present.
 *
 * Feeds hold every kill, test servers included (they carry a label). Rankings and totals count the real servers
 * only. A ship its credited pilot blew up from its own controls is no kill (KillStanding::AtControls): nothing here
 * lists, counts or finds it, which is why every question starts from the kills that are onTheBoard().
 */
class Board
{
    /** Relations Present::kill() reads; loading them up front keeps the number of queries the same for any page size. */
    private const array KILL_RELATIONS = [
        'killer.organization', 'victim.organization', 'ship.baseShip', 'ship.listedAs', 'killerShip.baseShip', 'killerShip.listedAs',
    ];

    /** The ship a kill counts for in a list: class names that go by one name are one ship. Goes with listed(). */
    private const string LISTED_SHIP = 'coalesce(listed.listed_as_id, listed.id)';

    /** The periods the rankings are made for. Each is kept on its own. */
    public const array RANKED_PERIODS = ['week', 'month', 'all'];

    private const string FRONT_KEY = 'board.front';

    /** The front page's own lists of what the apps reported: the busiest places of the day and the week's numbers. */
    private const string DANGEROUS_PLACES_KEY = 'board.dangerous-places';

    private const string ACTIVITY_KEY = 'board.activity';

    /** The lists a pilot's page can show. Each has a first page of its own. */
    private const array SIDES = ['all', 'kills', 'losses'];

    /** Ship types shown next to a pilot in a ranking: one row on a phone. */
    private const int RANKED_MARKS = 8;

    /** Ship types shown on a pilot's own page; more than anybody can tell apart. */
    private const int PILOT_MARKS = 60;

    private const int BIGGEST_KILLS = 6;

    private const int MORE_BY_KILLER = 5;

    private const int DANGEROUS_PLACES = 5;

    /** Length of the short lists beside a feed. */
    private const int SIDE_LIST = 5;

    private const int MORE_BY_KILLER_HOURS = 12;

    /** Many times what the game has; a report can name anything. */
    private const int SYSTEMS = 100;

    private const int SEARCHED_PLACES = 2000;

    /** One for the top of the empty front page and six for the row under it. */
    private const int SHOWCASED_SHIPS = 7;

    public function __construct(private readonly PlaceCatalog $places) {}

    /**
     * The newest kills of the whole board, for the home page and the kills page. Only the first page
     * without filters is cached: it is the one everybody looks at.
     *
     * @return array{data: list<array<string, mixed>>, older: string|null}
     */
    public function feed(string $url, ?string $cursor = null): array
    {
        $page = $this->position($cursor) === null ? $this->front()['page'] : $this->page(Kill::query()->onTheBoard(), $cursor);

        return $this->linked($page, $url);
    }

    /**
     * @return array{data: list<array<string, mixed>>, older: string|null}
     */
    public function filteredFeed(string $url, ?string $cursor, ?string $system, ?string $ship): array
    {
        if ($system === null && $ship === null) {
            return $this->feed($url, $cursor);
        }

        $kills = Kill::query()->onTheBoard()
            ->when($system !== null, fn (Builder $query) => $query->where('system', $system))
            // Read first: with the question inside, a name no ship has would make the database go through every kill.
            ->when($ship !== null, fn (Builder $query) => $query->whereIn(
                'ship_id', Ship::query()->whereRaw('lower(name) = ?', [mb_strtolower((string) $ship)])->pluck('id'),
            ));

        return $this->linked($this->page($kills, $cursor), $url, array_filter(['system' => $system, 'ship' => $ship]));
    }

    /**
     * Whether this cursor leads to an older page. A damaged one shows the first page, like none at all.
     */
    public function isOlderPage(?string $cursor): bool
    {
        return $this->position($cursor) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(): ?array
    {
        return $this->front()['page']['data'][0] ?? null;
    }

    /**
     * Ships to look at while the board is still empty: the longest for the top of the front page, the others for
     * the row under it. Only real ships with a picture of their own, and a different handful every day.
     *
     * @return list<array<string, mixed>>
     */
    public function showcase(): array
    {
        return $this->keepFresh('board.showcase', function (): array {
            $day = now()->toDateString();

            return Ship::query()
                ->with('listedAs')->whereNotNull('image_hash')->whereNull('base_ship_id')->whereNull('listed_as_id')->where('kind', ShipKind::Ship)
                ->get()
                ->unique('name')
                ->sortBy(fn (Ship $ship): int => crc32("{$day}/{$ship->class_name}"))
                ->take(self::SHOWCASED_SHIPS)
                ->sortByDesc('length')
                ->map(Present::ship(...))
                ->values()
                ->all();
        });
    }

    /**
     * Changes whenever a kill was added. It is cached together with the first page, so a page that sees a
     * new number also gets the kill it stands for.
     */
    public function latestId(): int
    {
        return $this->front()['latestId'];
    }

    /**
     * Star systems kills were reported from, for the filter of the kills page. Only those the site knows.
     *
     * @return list<string>
     */
    public function systems(): array
    {
        return $this->keepFresh('board.systems', function (): array {
            $reported = Kill::query()->onTheBoard()->whereNotNull('system')
                ->groupBy('system')->orderByRaw('count(*) desc')->limit(self::SYSTEMS)->pluck('system');
            $known = $this->places->known($reported->map(PlaceText::word(...))->all())['systems'];

            return $reported->intersect($known)->sort()->values()->all();
        });
    }

    /**
     * The leaderboards of a period. Pilots, organizations and ships are ranked by confirmed kills, and organizations
     * also by the ships their members lost in those kills. Places are nobody's score: they count everything the apps
     * reported, as on the front page.
     *
     * @param  'week'|'month'|'all'  $period
     * @return array{pilots: list<array<string, mixed>>, organizations: list<array<string, mixed>>, organizationLosses: list<array<string, mixed>>, ships: list<array<string, mixed>>, places: list<array<string, mixed>>, biggest: list<array<string, mixed>>}
     */
    public function rankings(string $period): array
    {
        return $this->keepFresh(self::rankingsKey($period), function () use ($period): array {
            $kills = fn (): Builder => $this->countedKills($period);

            return [
                'pilots' => $this->rankedPilots($kills),
                'organizations' => $this->rankedOrganizations($kills),
                'organizationLosses' => $this->rankedOrganizations($kills, 'losses'),
                'ships' => $this->shipCounts($kills(), (int) config('killboard.leaderboards.positions')),
                'places' => $this->rankedPlaces(fn (): Builder => $this->reportedKills($period), (int) config('killboard.leaderboards.positions')),
                'biggest' => $this->biggestKills($kills),
            ];
        });
    }

    /**
     * The places with the most kills in the past 24 hours, the deadliest first. A place is nobody's score, so this
     * is everything the apps reported, confirmed or not: it stands beside the feed and must not say "all quiet"
     * while the feed lists kills.
     *
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    public function dangerousPlaces(): array
    {
        return $this->keepFresh(self::DANGEROUS_PLACES_KEY, fn (): array => $this->rankedPlaces(
            fn (): Builder => $this->reportedKills('day'), self::DANGEROUS_PLACES,
        ));
    }

    /**
     * How much happened in the past seven days. This is no ranking and nobody's total, so it is everything the apps
     * reported, confirmed or not: it says how busy the board is.
     *
     * @return array{kills: int, pilots: int, organizations: int, ships: int, places: int}
     */
    public function activity(): array
    {
        return $this->keepFresh(self::ACTIVITY_KEY, function (): array {
            $kills = fn (): Builder => $this->reportedKills('week');
            $pilots = $kills()->whereNotNull('killer_id')->select('killer_id')->toBase()
                ->union($kills()->whereNotNull('victim_id')->select('victim_id')->toBase());

            return [
                'kills' => $kills()->count(),
                'pilots' => DB::query()->fromSub($pilots, 'pilots')->count(),
                'organizations' => Player::query()->whereIn('id', $pilots)->distinct()->count('organization_id'),
                'ships' => $this->listed($kills())->count(DB::raw('distinct '.self::LISTED_SHIP)),
                'places' => DB::query()->fromSub($kills()->whereNotNull('place')->select('system', 'place')->distinct()->toBase(), 'places')->count(),
            ];
        });
    }

    /**
     * Other kills by the same pilot around the same time.
     *
     * @return list<array<string, mixed>>
     */
    public function aroundTheSameTime(Kill $kill): array
    {
        if ($kill->killer_id === null) {
            return [];
        }

        return $this->present(Kill::query()->onTheBoard()
            ->where('killer_id', $kill->killer_id)
            ->whereKeyNot($kill->id)
            ->whereBetween('destroyed_at', [
                self::storedTime($kill->destroyed_at->copy()->subHours(self::MORE_BY_KILLER_HOURS)),
                self::storedTime($kill->destroyed_at->copy()->addHours(self::MORE_BY_KILLER_HOURS)),
            ])
            ->orderByDesc('destroyed_at')->orderByDesc('id')
            ->limit(self::MORE_BY_KILLER));
    }

    public function find(int $id): ?Kill
    {
        return Kill::query()->onTheBoard()->with(self::KILL_RELATIONS)->find($id);
    }

    /**
     * What is known about one pilot: how much they destroyed and lost, what they destroyed most, with which ships and
     * where. Kept like the facts of an organization, but forgotten when one of the pilot's kills or losses is recorded
     * or changes (refresh): a pilot looks at these numbers right after a fight.
     *
     * @return array{tally: array{kills: int, losses: int, waiting: int}, marks: list<array{ship: array<string, mixed>, count: int}>, flown: list<array{ship: array<string, mixed>, count: int}>, places: list<array{system: string|null, place: string, url: string|null, kills: int}>}
     */
    public function pilotFacts(Player $player): array
    {
        return $this->keepFresh(self::pilotKey($player->id), fn (): array => [
            'tally' => $this->pilotTally($player),
            'marks' => $this->pilotMarks($player),
            'flown' => $this->pilotFlown($player),
            'places' => $this->pilotPlaces($player),
        ]);
    }

    /**
     * @param  'all'|'kills'|'losses'  $show
     * @return array{data: list<array<string, mixed>>, older: string|null}
     */
    public function pilotFeed(Player $player, string $show, string $url, ?string $cursor): array
    {
        $kills = match ($show) {
            'kills' => Kill::query()->onTheBoard()->where('killer_id', $player->id),
            'losses' => Kill::query()->onTheBoard()->where('victim_id', $player->id),
            'all' => Kill::query()->onTheBoard()->where(fn (Builder $query) => $query->where('killer_id', $player->id)->orWhere('victim_id', $player->id)),
        };

        return $this->linked($this->pageOf(self::pilotKey($player->id).".feed.{$show}", $kills, $cursor), $url, self::shown($show));
    }

    /**
     * "waiting" are this pilot's kills and losses that are listed but not counted, because only one of the two apps
     * has sent them so far.
     *
     * @return array{kills: int, losses: int, waiting: int}
     */
    private function pilotTally(Player $player): array
    {
        $waiting = fn (HasMany $kills): int => $kills->live()->where('standing', KillStanding::Unconfirmed)->count();

        return [
            'kills' => $player->kills()->counted()->count(),
            'losses' => $player->losses()->counted()->count(),
            'waiting' => $waiting($player->kills()) + $waiting($player->losses()),
        ];
    }

    /**
     * What this pilot destroyed most.
     *
     * @return list<array{ship: array<string, mixed>, count: int}>
     */
    private function pilotMarks(Player $player): array
    {
        return $this->shipCounts($player->kills()->getQuery()->counted(), self::PILOT_MARKS);
    }

    /**
     * The ships this pilot got the most kills with.
     *
     * @return list<array{ship: array<string, mixed>, count: int}>
     */
    private function pilotFlown(Player $player): array
    {
        return $this->shipCounts(
            $player->kills()->getQuery()->counted()->whereNotNull('killer_ship_id'), self::SIDE_LIST, 'killer_ship_id',
        );
    }

    /**
     * Where this pilot got the most kills.
     *
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    private function pilotPlaces(Player $player): array
    {
        return $this->rankedPlaces(fn (): Builder => $player->kills()->getQuery()->counted(), self::SIDE_LIST);
    }

    /**
     * What is known about one organization: how much its present members did, also before they joined, who they are,
     * what they destroyed most and where.
     *
     * @return array{tally: array{kills: int, losses: int}, pilots: list<array<string, mixed>>, marks: list<array{ship: array<string, mixed>, count: int}>, places: list<array<string, mixed>>}
     */
    public function organizationFacts(Organization $organization): array
    {
        return $this->keepFresh("board.organization.{$organization->id}", function () use ($organization): array {
            $members = $this->membersOf($organization);
            $kills = fn (): Builder => $this->countedKills('all')->whereIn('killer_id', $members);

            return [
                'tally' => ['kills' => $kills()->count(), 'losses' => $this->countedKills('all')->whereIn('victim_id', $members)->count()],
                'pilots' => $this->rankedPilots($kills),
                'marks' => $this->shipCounts($kills(), self::SIDE_LIST),
                'places' => $this->rankedPlaces($kills, self::SIDE_LIST),
            ];
        });
    }

    /**
     * @param  'all'|'kills'|'losses'  $show
     * @return array{data: list<array<string, mixed>>, older: string|null}
     */
    public function organizationFeed(Organization $organization, string $show, string $url, ?string $cursor): array
    {
        $members = $this->membersOf($organization);
        $scored = Kill::query()->onTheBoard()->whereIn('killer_id', $members);
        $lost = Kill::query()->onTheBoard()->whereIn('victim_id', $members);
        $kills = match ($show) {
            'kills' => $scored,
            'losses' => $lost,
            'all' => $this->newestOfBoth($scored, $lost, $cursor),
        };

        return $this->linked($this->page($kills, $cursor), $url, self::shown($show));
    }

    /**
     * What is known about one ship type: kills scored with it, how often it was lost, who hunts it and where.
     *
     * @return array{tally: array{kills: int, losses: int}, pilots: list<array<string, mixed>>, places: list<array<string, mixed>>}
     */
    public function shipFacts(Ship $ship): array
    {
        return $this->keepFresh("board.ship.{$ship->id}", function () use ($ship): array {
            $classIds = $this->classIds($ship);
            $lost = fn (): Builder => $this->countedKills('all')->whereIn('ship_id', $classIds);

            return [
                'tally' => ['kills' => $this->countedKills('all')->whereIn('killer_ship_id', $classIds)->count(), 'losses' => $lost()->count()],
                'pilots' => $this->rankedPilots($lost),
                'places' => $this->rankedPlaces($lost, self::SIDE_LIST),
            ];
        });
    }

    /**
     * @param  'all'|'kills'|'losses'  $show
     * @return array{data: list<array<string, mixed>>, older: string|null}
     */
    public function shipFeed(Ship $ship, string $show, string $url, ?string $cursor): array
    {
        $classIds = $this->classIds($ship);
        $kills = Kill::query()->onTheBoard()->where(fn (Builder $query) => match ($show) {
            'kills' => $query->whereIn('killer_ship_id', $classIds),
            'losses' => $query->whereIn('ship_id', $classIds),
            'all' => $query->whereIn('killer_ship_id', $classIds)->orWhereIn('ship_id', $classIds),
        });

        return $this->linked($this->page($kills, $cursor), $url, self::shown($show));
    }

    public function hasKillsAt(string $system, ?string $place): bool
    {
        // Postgres answers a NUL character with an error instead of "not found".
        return ! str_contains($system.$place, "\0")
            && $this->killsAt($system, $place)->exists();
    }

    /**
     * What is known about a star system or one place in it. A system also lists its deadliest places. How much
     * happened there is everything the apps reported, like the feed under it; who destroyed the most there and what
     * was destroyed most are rankings, and count confirmed kills only.
     *
     * @return array{tally: array{day: int, week: int, all: int}, pilots: list<array<string, mixed>>, ships: list<array<string, mixed>>, places: list<array<string, mixed>>}
     */
    public function placeFacts(string $system, ?string $place): array
    {
        return $this->keepFresh(self::placeKey($system, $place), function () use ($system, $place): array {
            $reported = fn (string $period = 'all'): Builder => $this->killsAt($system, $place, $this->reportedKills($period));
            $counted = fn (): Builder => $this->killsAt($system, $place, $this->countedKills('all'));

            return [
                'tally' => ['day' => $reported('day')->count(), 'week' => $reported('week')->count(), 'all' => $reported()->count()],
                'pilots' => $this->rankedPilots($counted),
                'ships' => $this->shipCounts($counted(), self::SIDE_LIST),
                'places' => $place === null ? $this->rankedPlaces($reported, (int) config('killboard.leaderboards.positions')) : [],
            ];
        });
    }

    /**
     * @return array{data: list<array<string, mixed>>, older: string|null}
     */
    public function placeFeed(string $system, ?string $place, string $url, ?string $cursor): array
    {
        return $this->linked($this->pageOf(self::placeKey($system, $place).'.feed', $this->killsAt($system, $place), $cursor), $url);
    }

    /**
     * Places whose name or system contains the text, the deadliest first. When there are none, places whose name
     * or system is the text but for a typing mistake: those with the fewest mistakes first.
     *
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    public function placesNamed(string $text, int $limit): array
    {
        $all = $this->keepFresh('board.places', fn (): array => $this->rankedPlaces(
            fn (): Builder => $this->countedKills('all')->whereNotNull('system'), self::SEARCHED_PLACES,
        ));

        $named = array_values(array_filter(
            $all, fn (array $place): bool => mb_stripos("{$place['place']} {$place['system']}", $text) !== false,
        ));

        if ($named === []) {
            $mistakes = [];

            foreach ($all as $place) {
                $count = Spelling::mistakes($text, $place['place'], (string) $place['system']);

                if ($count !== null) {
                    $mistakes[] = [$count, $place];
                }
            }

            usort($mistakes, fn (array $one, array $other): int => $one[0] <=> $other[0]);
            $named = array_column($mistakes, 1);
        }

        return array_slice($named, 0, $limit);
    }

    /**
     * Shows a kill that was just recorded or changed to the next visitor: on the front page and, when the caller says
     * which kills it is about, on the pages of their killers and victims and in the lists of their star systems and
     * places. Rankings are left alone: they are expensive and refresh themselves within a minute.
     *
     * One kind of kill does not wait that minute: one that is told both as a kill and as off the board
     * (KillStanding::AtControls). It has just left the board or come back, so its own page and perhaps the page of its
     * place are gone or new, and what links to them or counts the kills there must not go on as before. Built again
     * for it are the front page's list of places and numbers of the week, and what is known about its star system and
     * its place, where it was and where it is: how much happened there and, for a star system, its places. When the
     * kill was in the rankings, because it counted on a real server, they are built again too: the biggest ships
     * destroyed link to its page. A kill leaves the board far less often than one arrives, for which all this would
     * cost too much, and one that counted has the reports of two accounts, so nobody can make it happen alone.
     *
     * Still following within the minute: the places on the leaderboards when the kill had not counted, the numbers of
     * organizations and of ship types, the search, and the star systems to choose from on the kills page.
     *
     * Forgetting reaches only the machine that does it. With several machines each keeps these pages on its own disk,
     * and the others never hear of the kill. So nothing may count on being forgotten: every entry also ends by itself,
     * a list after a few seconds and a pilot's numbers like the rankings.
     *
     * @param  iterable<Kill>  $kills  the kills this is about; one that moved to another pilot or place, left the board or came back
     *                                 also as it was before, and the kills that count or no longer count because of it
     * @param  iterable<int|null>  $pilots  ids of pilots whose pages changed without a kill, or that were noted while many kills changed
     * @param  iterable<array{string|null, string|null}>  $places  star system and place, noted in the same way
     */
    public function refresh(iterable $kills = [], iterable $pilots = [], iterable $places = []): void
    {
        $keys = [self::FRONT_KEY];

        foreach (collect($kills)->groupBy(fn (Kill $kill): int => $kill->id) as $asItIsAndWas) {
            $leftOrCameBack = $asItIsAndWas->contains(fn (Kill $kill): bool => $kill->standing === KillStanding::AtControls);

            foreach ($asItIsAndWas as $kill) {
                array_push($keys, ...self::pilotKeys($kill->killer_id), ...self::pilotKeys($kill->victim_id), ...self::placeKeys($kill->system, $kill->place));

                if ($leftOrCameBack) {
                    array_push($keys, self::DANGEROUS_PLACES_KEY, self::ACTIVITY_KEY, ...self::placeFactKeys($kill->system, $kill->place));
                }
            }

            if ($leftOrCameBack && $asItIsAndWas->contains(self::isRanked(...))) {
                array_push($keys, ...array_map(self::rankingsKey(...), self::RANKED_PERIODS));
            }
        }

        foreach ($pilots as $playerId) {
            array_push($keys, ...self::pilotKeys($playerId));
        }

        foreach ($places as [$system, $place]) {
            array_push($keys, ...self::placeKeys($system, $place));
        }

        foreach (array_unique($keys) as $key) {
            $this->cache()->forget($key);
        }
    }

    /**
     * The first page of the feed and the id of the newest kill.
     *
     * @return array{page: array{data: list<array<string, mixed>>, next: string|null}, latestId: int}
     */
    private function front(): array
    {
        return $this->keepBriefly(self::FRONT_KEY, function (): array {
            // Read before the page: a kill that arrives in between shows up one poll later, never not at all.
            $latestId = (int) Kill::query()->onTheBoard()->max('id');

            return ['page' => $this->page(Kill::query()->onTheBoard(), null), 'latestId' => $latestId];
        });
    }

    /**
     * One page of the kills of a pilot or a place. The first page is the one everybody opens, so it is kept like the
     * first page of the board. An older page is read for every visit: there are far too many of them to keep.
     *
     * @param  Builder<Kill>  $kills
     * @return array{data: list<array<string, mixed>>, next: string|null}
     */
    private function pageOf(string $key, Builder $kills, ?string $cursor): array
    {
        return $this->position($cursor) === null
            ? $this->keepBriefly($key, fn (): array => $this->page($kills, null))
            : $this->page($kills, $cursor);
    }

    /**
     * An answer that is asked for all the time and has to show a new kill: kept for a few seconds only, and built by
     * one visitor at a time while the others wait for it, but not forever.
     *
     * @template T of array
     *
     * @param  Closure(): T  $build
     * @return T
     */
    private function keepBriefly(string $key, Closure $build): array
    {
        $cached = $this->cache()->get($key);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            return $this->cache()->lock("{$key}.lock", 10)
                ->betweenBlockedAttemptsSleepFor(50)
                ->block(3, fn (): array => $this->cache()->remember($key, (int) config('killboard.feed.cache_seconds'), $build));
        } catch (LockTimeoutException) {
            return $build();
        }
    }

    /**
     * One page of kills, newest first. The cursor is the place of the last kill on the page ("milliseconds-id"),
     * not a page number, so kills that arrive while somebody reads on are neither repeated nor skipped.
     * Laravel's own cursor drops the milliseconds and would skip kills within the same second.
     *
     * @param  Builder<Kill>  $kills
     * @return array{data: list<array<string, mixed>>, next: string|null}
     */
    private function page(Builder $kills, ?string $cursor): array
    {
        $perPage = (int) config('killboard.feed.per_page');
        $found = $this->newest($kills, $cursor)->with(self::KILL_RELATIONS)->get();

        $page = $found->take($perPage);
        $last = $found->count() > $perPage ? $page->last() : null;

        return [
            'data' => $page->map(Present::kill(...))->values()->all(),
            'next' => $last === null ? null : "{$last->destroyed_at->getTimestampMs()}-{$last->id}",
        ];
    }

    /**
     * The kills of one page and one more, which tells whether there is another page.
     *
     * @param  Builder<Kill>  $kills
     * @return Builder<Kill>
     */
    private function newest(Builder $kills, ?string $cursor): Builder
    {
        $position = $this->position($cursor);

        return $kills
            ->when($position !== null, fn (Builder $query) => $query->whereRowValues(['destroyed_at', 'id'], '<', $position ?? []))
            ->orderByDesc('destroyed_at')->orderByDesc('id')
            ->limit((int) config('killboard.feed.per_page') + 1);
    }

    /**
     * The kills in either list that can be on this page. Asked with "or", the database would go through the whole
     * board to fill the page of an organization that has only a few kills.
     *
     * @param  Builder<Kill>  $one
     * @param  Builder<Kill>  $other
     * @return Builder<Kill>
     */
    private function newestOfBoth(Builder $one, Builder $other, ?string $cursor): Builder
    {
        // Each list is wrapped, because SQLite allows no order and limit directly inside a union.
        $ids = fn (Builder $kills) => DB::query()
            ->fromSub($this->newest($kills, $cursor)->select('id', 'destroyed_at')->toBase(), 'newest')->select('id');

        return Kill::query()->whereIn('id', $ids($one)->union($ids($other)));
    }

    /**
     * @return array{string, int}|null null for a missing or damaged cursor, which means the first page
     */
    private function position(?string $cursor): ?array
    {
        if ($cursor === null || preg_match('/^(\d{1,13})-(\d{1,18})$/', $cursor, $parts) !== 1) {
            return null;
        }

        return [self::storedTime(Carbon::createFromTimestampMs((int) $parts[1])), (int) $parts[2]];
    }

    /**
     * @param  array{data: list<array<string, mixed>>, next: string|null}  $page
     * @param  array<string, string>  $filters
     * @return array{data: list<array<string, mixed>>, older: string|null}
     */
    private function linked(array $page, string $url, array $filters = []): array
    {
        return [
            'data' => $page['data'],
            'older' => $page['next'] === null ? null : $url.'?'.http_build_query([...$filters, 'cursor' => $page['next']]),
        ];
    }

    /**
     * @param  'all'|'kills'|'losses'  $show
     * @return array<string, string> the part of the address that keeps the next page on the same list
     */
    private static function shown(string $show): array
    {
        return $show === 'all' ? [] : ['show' => $show];
    }

    /**
     * @param  Builder<Kill>|null  $kills
     * @return Builder<Kill>
     */
    private function killsAt(string $system, ?string $place, ?Builder $kills = null): Builder
    {
        return ($kills ?? Kill::query()->onTheBoard())->where('system', $system)
            ->when($place !== null, fn (Builder $query) => $query->where('place', $place));
    }

    /**
     * Kills that count within the period: every ranking and every total of pilots, organizations and ships is made
     * of these, and of no others.
     *
     * @return Builder<Kill>
     */
    private function countedKills(string $period): Builder
    {
        return $this->within(Kill::query()->counted(), $period);
    }

    /**
     * Every kill the apps reported from a real server within the period, counted or not: what the numbers of the
     * past week and the numbers of places are made of. A ship blown up from its own controls is no kill, and not
     * among them.
     *
     * @return Builder<Kill>
     */
    private function reportedKills(string $period): Builder
    {
        return $this->within(Kill::query()->onTheBoard()->live(), $period);
    }

    /**
     * @param  Builder<Kill>  $kills
     * @return Builder<Kill>
     */
    private function within(Builder $kills, string $period): Builder
    {
        $days = match ($period) {
            'day' => 1,
            'week' => 7,
            'month' => 30,
            'all' => null,
        };

        return $kills
            ->when($days !== null, fn (Builder $query) => $query->where('destroyed_at', '>=', self::storedTime(now()->subDays((int) $days))));
    }

    /**
     * @param  Closure(): Builder<Kill>  $kills
     * @return list<array{pilot: array<string, mixed>, kills: int, marks: list<array<string, mixed>>}>
     */
    private function rankedPilots(Closure $kills): array
    {
        $counts = $kills()->whereNotNull('killer_id')
            ->groupBy('killer_id')->selectRaw('killer_id, count(*) as total')
            ->orderByDesc('total')->orderBy('killer_id')
            ->limit((int) config('killboard.leaderboards.positions'))
            ->pluck('total', 'killer_id');

        $players = Player::query()->with('organization')->findMany($counts->keys())->keyBy('id');
        $marks = $this->marksOf($kills, $counts->keys()->all());

        return $counts->map(fn (int $total, int $playerId): array => [
            'pilot' => Present::pilot($players[$playerId]),
            'kills' => $total,
            'marks' => $marks[$playerId] ?? [],
        ])->values()->all();
    }

    /**
     * What each of these pilots destroyed most, with one query for all of them together.
     *
     * @param  Closure(): Builder<Kill>  $kills
     * @param  list<int>  $playerIds
     * @return array<int, list<array{ship: array<string, mixed>, count: int}>>
     */
    private function marksOf(Closure $kills, array $playerIds): array
    {
        $rows = $this->listed($kills()->whereIn('killer_id', $playerIds))
            ->groupByRaw('killer_id, '.self::LISTED_SHIP)->selectRaw('killer_id, '.self::LISTED_SHIP.' as ship, count(*) as total')
            ->orderByDesc('total')->orderBy('ship')
            ->toBase()->get()
            ->groupBy('killer_id')
            ->map(fn ($ofPilot) => $ofPilot->take(self::RANKED_MARKS));

        $ships = Ship::query()->with('baseShip', 'listedAs')->findMany($rows->flatten(1)->pluck('ship')->unique())->keyBy('id');

        return $rows->map(fn ($ofPilot): array => $ofPilot
            ->map(fn (object $row): array => Present::shipCount($ships[$row->ship], (int) $row->total))
            ->values()->all())->all();
    }

    /**
     * The organizations whose members scored the most of these kills, or lost the most ships in them. Either way a
     * kill goes to the public main organization its pilot is in today, and to none when the pilot shows none. A kill
     * inside one organization is a kill for it and a loss for it.
     *
     * @param  Closure(): Builder<Kill>  $kills
     * @param  'kills'|'losses'  $counted
     * @return list<array{organization: array<string, mixed>, kills?: int, losses?: int}>
     */
    private function rankedOrganizations(Closure $kills, string $counted = 'kills'): array
    {
        $counts = $kills()->join('players', 'players.id', '=', $counted === 'losses' ? 'kills.victim_id' : 'kills.killer_id')
            ->whereNotNull('players.organization_id')
            ->groupBy('players.organization_id')->selectRaw('players.organization_id, count(*) as total')
            ->orderByDesc('total')->orderBy('players.organization_id')
            ->limit((int) config('killboard.leaderboards.positions'))
            ->pluck('total', 'organization_id');

        $organizations = Organization::query()->findMany($counts->keys())->keyBy('id');

        return $counts->map(fn (int $total, int $organizationId): array => [
            'organization' => Present::organization($organizations[$organizationId]),
            $counted => $total,
        ])->values()->all();
    }

    /**
     * @param  Closure(): Builder<Kill>  $kills
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    private function rankedPlaces(Closure $kills, int $limit): array
    {
        return $kills()->whereNotNull('place')
            ->groupBy('system', 'place')->selectRaw('system, place, count(*) as total')
            ->orderByDesc('total')->orderBy('place')
            ->limit($limit)
            ->toBase()->get()
            ->map(fn (object $row): array => Present::rankedPlace($row->system, $row->place, (int) $row->total))
            ->all();
    }

    /**
     * The biggest ship types that were destroyed, each with its latest kill, so that one popular target does
     * not fill the whole list.
     *
     * @param  Closure(): Builder<Kill>  $kills
     * @return list<array<string, mixed>>
     */
    private function biggestKills(Closure $kills): array
    {
        return $this->present($kills()->join('ships', 'ships.id', '=', 'kills.ship_id')->select('kills.*')
            ->whereNotNull('ships.length')
            ->whereIn('kills.id', $this->listed($kills())->groupByRaw(self::LISTED_SHIP)->selectRaw('max(kills.id)'))
            ->orderByDesc('ships.length')->orderByDesc('kills.destroyed_at')->orderByDesc('kills.id')
            ->limit(self::BIGGEST_KILLS));
    }

    /**
     * How often each ship type was destroyed (or flown by the killer), the most frequent first.
     *
     * @param  Builder<Kill>  $kills
     * @param  'ship_id'|'killer_ship_id'  $column
     * @return list<array{ship: array<string, mixed>, count: int}>
     */
    private function shipCounts(Builder $kills, int $limit, string $column = 'ship_id'): array
    {
        $counts = $this->listed($kills, $column)
            ->groupByRaw(self::LISTED_SHIP)->selectRaw(self::LISTED_SHIP.' as ship, count(*) as total')
            ->orderByDesc('total')->orderBy('ship')
            ->limit($limit)->pluck('total', 'ship');

        $ships = Ship::query()->with('baseShip', 'listedAs')->findMany($counts->keys())->keyBy('id');

        return $counts->map(fn (int $total, int $shipId): array => Present::shipCount($ships[$shipId], $total))->values()->all();
    }

    /**
     * These kills together with the ship each one counts for, which LISTED_SHIP names.
     *
     * @param  Builder<Kill>  $kills
     * @param  'ship_id'|'killer_ship_id'  $column
     * @return Builder<Kill>
     */
    private function listed(Builder $kills, string $column = 'ship_id'): Builder
    {
        return $kills->join('ships as listed', 'listed.id', '=', "kills.{$column}");
    }

    /**
     * This ship's own id and those of the class names that are listed as it.
     *
     * @return list<int>
     */
    private function classIds(Ship $ship): array
    {
        return Ship::query()->where('listed_as_id', $ship->id)->pluck('id')->push($ship->id)->all();
    }

    /**
     * @param  Builder<Kill>  $kills
     * @return list<array<string, mixed>>
     */
    private function present(Builder $kills): array
    {
        return $kills->with(self::KILL_RELATIONS)->get()->map(Present::kill(...))->values()->all();
    }

    /**
     * @return Builder<Player>
     */
    private function membersOf(Organization $organization): Builder
    {
        return Player::query()->select('id')->where('organization_id', $organization->id);
    }

    /**
     * Expensive answers: a visitor always gets the stored one at once, and an old one is rebuilt after the
     * response was sent. The lock has an end, so a worker that dies while rebuilding does not block it for good.
     *
     * @template T of array
     *
     * @param  Closure(): T  $build
     * @return T
     */
    private function keepFresh(string $key, Closure $build): array
    {
        return $this->cache()->flexible($key, config('killboard.leaderboards.cache_seconds'), $build, ['seconds' => 30]);
    }

    private function cache(): Repository
    {
        return Cache::store(config('killboard.cache_store'));
    }

    /**
     * Whether the rankings count this kill: what Kill::counted() asks the database, for a kill at hand.
     */
    private static function isRanked(Kill $kill): bool
    {
        return $kill->standing === KillStanding::Counted && in_array($kill->environment, Kill::REAL_SERVERS, true);
    }

    private static function rankingsKey(string $period): string
    {
        return "board.rankings.{$period}";
    }

    private static function pilotKey(int $playerId): string
    {
        return "board.pilot.{$playerId}";
    }

    private static function placeKey(string $system, ?string $place): string
    {
        return 'board.place.'.sha1("{$system}/{$place}");
    }

    /**
     * Everything that is kept about one pilot: the facts and the first page of each list.
     *
     * @return list<string>
     */
    private static function pilotKeys(?int $playerId): array
    {
        if ($playerId === null) {
            return [];
        }

        $key = self::pilotKey($playerId);

        return [$key, ...array_map(fn (string $show): string => "{$key}.feed.{$show}", self::SIDES)];
    }

    /**
     * The lists a kill at this place is on: that of its star system and that of the place itself. Their facts are
     * rankings and stay.
     *
     * @return list<string>
     */
    private static function placeKeys(?string $system, ?string $place): array
    {
        return array_map(fn (string $key): string => "{$key}.feed", self::placeFactKeys($system, $place));
    }

    /**
     * What is known about the star system and the place of a kill (placeFacts).
     *
     * @return list<string>
     */
    private static function placeFactKeys(?string $system, ?string $place): array
    {
        return match (true) {
            $system === null => [],
            $place === null => [self::placeKey($system, null)],
            default => [self::placeKey($system, null), self::placeKey($system, $place)],
        };
    }

    /**
     * The exact text the database compares with. Passing the date itself would drop its milliseconds.
     */
    private static function storedTime(Carbon $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.v');
    }
}
