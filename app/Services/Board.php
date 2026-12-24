<?php

namespace App\Services;

use App\Enums\KillStanding;
use App\Enums\ShipKind;
use App\Models\Ban;
use App\Models\Kill;
use App\Models\Organization;
use App\Models\Player;
use App\Models\Ship;
use App\Services\Places\PlaceCatalog;
use App\Services\Places\PlaceText;
use App\Support\Present;
use App\Support\Spelling;
use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Everything the public pages read. Answers are plain arrays in the shapes of App\Support\Present.
 *
 * Feeds hold every kill, test servers included (they carry a label). Every number counts the real servers only, and
 * comes as two: all kills, and the confirmed ones among them. The lists of an entity's page and of the front page count
 * all kills, like the totals beside them. Only the leaderboards are split: one of unconfirmed kills and one of
 * confirmed kills, with suspicious ones on neither. A ship its credited pilot blew up from its own controls is no kill
 * (KillStanding::AtControls), and the kills of a banned pilot are hidden until the ban is over: nothing here lists,
 * counts or finds them, which is why every question starts from the kills that are onTheBoard().
 */
class Board
{
    /** Relations Present::kill() reads; loading them up front keeps the number of queries the same for any page size. */
    public const array KILL_RELATIONS = [
        'killer.organization', 'victim.organization', 'ship.baseShip', 'ship.listedAs', 'killerShip.baseShip', 'killerShip.listedAs',
    ];

    /** The ship a kill counts for in a list: class names that go by one name are one ship. Goes with listed(). */
    private const string LISTED_SHIP = 'coalesce(listed.listed_as_id, listed.id)';

    /** How many of the counted kills are confirmed (Kill::counted(), for kills that are from the real servers anyway). */
    private const string CONFIRMED = "coalesce(sum(case when kills.standing = '".KillStanding::Counted->value."' then 1 else 0 end), 0)";

    /** The two leaderboards. The first is what everybody sees who does not choose: most kills are unconfirmed. */
    public const array BOARDS = ['unconfirmed', 'confirmed'];

    /** The periods the rankings are made for. Each is kept on its own. */
    public const array RANKED_PERIODS = ['week', 'month', 'all'];

    /**
     * What every key starts with. The number goes up whenever the form of a stored answer changes, so that one from
     * before a deploy is never read as if it had the new form.
     */
    private const string KEPT = 'board.3.';

    private const string FRONT_KEY = self::KEPT.'front';

    /** The front page's own lists of all kills: the busiest places of the day, and the week's numbers and ships. */
    private const string DANGEROUS_PLACES_KEY = self::KEPT.'dangerous-places';

    private const string ACTIVITY_KEY = self::KEPT.'activity';

    private const string SHIPS_OF_THE_WEEK_KEY = self::KEPT.'ships-of-the-week';

    /** When a kill last left the board (keepLinked). */
    private const string KILL_LEFT_KEY = self::KEPT.'kill-left';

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

    /** Victims whose pages follow at once when somebody is banned. An admin waits for it; the others' follow by themselves. */
    private const int VICTIMS_TOLD = 500;

    private const int SEARCHED_PLACES = 2000;

    /** One for the top of the empty front page and six for the row under it. */
    private const int SHOWCASED_SHIPS = 7;

    public function __construct(private readonly PlaceCatalog $places, private readonly Sitemap $sitemap) {}

    /**
     * The newest kills of the whole board, for the home page and the kills page. Only the first page
     * without filters is cached: it is the one everybody looks at.
     *
     * @return array{data: list<array<string, mixed>>, older: string|null, newest: string|null}
     */
    public function feed(string $url, ?string $cursor = null): array
    {
        $page = $this->position($cursor) === null ? $this->front()['page'] : $this->page(Kill::query()->onTheBoard(), $cursor);

        return $this->linked($page, $url, $cursor);
    }

    /**
     * @return array{data: list<array<string, mixed>>, older: string|null, newest: string|null}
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

        return $this->linked($this->page($kills, $cursor), $url, $cursor, array_filter(['system' => $system, 'ship' => $ship]));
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
        return $this->keepFresh(self::KEPT.'showcase', function (): array {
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
     * Changes whenever something the first page shows has changed: a new kill, one that was confirmed, got its victim's
     * name or left the board, a pilot's new picture. It is cached together with that page, so a page that sees a new
     * version also gets what it stands for.
     */
    public function version(): string
    {
        return $this->front()['version'];
    }

    /**
     * Star systems kills were reported from, for the filter of the kills page. Only those the site knows.
     *
     * @return list<string>
     */
    public function systems(): array
    {
        return array_column($this->knownSystems(), 'place');
    }

    /**
     * The same star systems as rows of the search, each with the number of its kills on the real servers.
     *
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    private function knownSystems(): array
    {
        return $this->keepFresh(self::KEPT.'systems', function (): array {
            $isReal = 'case when environment in ('.implode(', ', array_fill(0, count(Kill::REAL_SERVERS), '?')).') then 1 else 0 end';
            $kills = Kill::query()->onTheBoard()->whereNotNull('system')
                ->groupBy('system')->selectRaw("system, sum({$isReal}) as total", Kill::REAL_SERVERS)
                ->orderByRaw('count(*) desc')->limit(self::SYSTEMS)->toBase()->pluck('total', 'system');
            $known = $this->places->known($kills->keys()->map(PlaceText::word(...))->all())['systems'];

            return $kills->only($known)->sortKeys()
                ->map(fn (int|string $total, string $system): array => Present::rankedPlace($system, null, (int) $total))
                ->values()->all();
        });
    }

    /**
     * One of the two leaderboards within a period. Every list on it is made of the kills of that board, and of no
     * others: pilots, organizations and ship types by kills, organizations also by the ships their members lost,
     * places, and the biggest ships. "other" says whether the other board has any pilot in this period, so that an
     * empty one can offer it.
     *
     * With three million kills, most of them unconfirmed, the board of unconfirmed kills of all time goes through
     * nearly all of them: some seconds of the database, at most once a minute, and after the answer was sent
     * (keepFresh). That is accepted. Counters that are kept day by day are planned for a million kills.
     *
     * @param  'unconfirmed'|'confirmed'  $board
     * @param  'week'|'month'|'all'  $period
     * @return array{pilots: list<array<string, mixed>>, organizations: list<array<string, mixed>>, organizationLosses: list<array<string, mixed>>, ships: list<array<string, mixed>>, places: list<array<string, mixed>>, biggest: list<array<string, mixed>>, other: bool}
     */
    public function rankings(string $board, string $period): array
    {
        return $this->keepLinked(self::rankingsKey($board, $period), function () use ($board, $period): array {
            $kills = fn (): Builder => $this->killsOf($board, $period);
            $positions = (int) config('killboard.leaderboards.positions');

            return [
                'pilots' => $this->rankedPilots($kills, isOneBoard: true),
                'organizations' => $this->rankedOrganizations($kills),
                'organizationLosses' => $this->rankedOrganizations($kills, 'losses'),
                'ships' => $this->shipCounts($kills(), $positions),
                'places' => $this->rankedPlaces($kills, $positions),
                'biggest' => $this->biggestKills($kills),
                'other' => $this->killsOf($board === 'confirmed' ? 'unconfirmed' : 'confirmed', $period)->whereNotNull('killer_id')->exists(),
            ];
        });
    }

    /**
     * The places with the most kills in the past 24 hours, the deadliest first.
     *
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    public function dangerousPlaces(): array
    {
        return $this->keepLinked(self::DANGEROUS_PLACES_KEY, fn (): array => $this->rankedPlaces(
            fn (): Builder => $this->reportedKills('day'), self::DANGEROUS_PLACES,
        ));
    }

    /**
     * How much happened in the past seven days. "pilots" are those who destroyed a ship, and "organizations" are
     * theirs: of a victim the board often knows nothing but a number, so counting them would count only some.
     *
     * @return array{kills: int, confirmed: int, pilots: int, organizations: int, ships: int, places: int}
     */
    public function activity(): array
    {
        return $this->keepLinked(self::ACTIVITY_KEY, function (): array {
            $kills = fn (): Builder => $this->reportedKills('week');
            $score = self::score($kills());

            return [
                'kills' => $score['total'],
                'confirmed' => $score['confirmed'],
                'pilots' => $kills()->distinct()->count('killer_id'),
                'organizations' => Player::query()->whereIn('id', $kills()->whereNotNull('killer_id')->select('killer_id'))->distinct()->count('organization_id'),
                'ships' => $this->listed($kills())->count(DB::raw('distinct '.self::LISTED_SHIP)),
                'places' => DB::query()->fromSub($kills()->whereNotNull('place')->select('system', 'place')->distinct()->toBase(), 'places')->count(),
            ];
        });
    }

    /**
     * The ship types destroyed most in the past seven days, and the biggest ones, of all kills.
     *
     * @return array{ships: list<array{ship: array<string, mixed>, count: int}>, biggest: list<array<string, mixed>>}
     */
    public function shipsOfTheWeek(): array
    {
        return $this->keepLinked(self::SHIPS_OF_THE_WEEK_KEY, function (): array {
            $kills = fn (): Builder => $this->reportedKills('week');

            return ['ships' => $this->shipCounts($kills(), self::SIDE_LIST), 'biggest' => $this->biggestKills($kills)];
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
     * or changes (refresh): a pilot looks at these numbers right after a fight. The ban is kept with them, and with
     * its end, so that the page never says "banned" beside the kills, or shows none without a reason.
     *
     * @return array{ban: array{isProven: bool}|null, banEnds: int|null, tally: array{kills: array{total: int, confirmed: int}, losses: array{total: int, confirmed: int}}, marks: list<array{ship: array<string, mixed>, count: int}>, flown: list<array{ship: array<string, mixed>, count: int}>, places: list<array{system: string|null, place: string, url: string|null, kills: int}>}
     */
    public function pilotFacts(Player $player): array
    {
        $facts = $this->keptFactsOf($player);

        if ($facts['banEnds'] !== null && $facts['banEnds'] <= now()->getTimestamp()) {
            // The ban has ended by itself since. Nobody said so here, and the list of kills is up to date much sooner.
            $this->refresh(pilots: [$player->id]);
            $facts = $this->keptFactsOf($player);
        }

        return $facts;
    }

    /**
     * @return array<string, mixed>
     */
    private function keptFactsOf(Player $player): array
    {
        return $this->keepFresh(self::pilotKey($player->id), function () use ($player): array {
            $kills = fn (): Builder => $this->reportedKills('all')->where('killer_id', $player->id);

            return [
                ...self::banOn($player),
                'tally' => ['kills' => self::score($kills()), 'losses' => self::score($this->reportedKills('all')->where('victim_id', $player->id))],
                'marks' => $this->shipCounts($kills(), self::PILOT_MARKS),
                'flown' => $this->shipCounts($kills()->whereNotNull('killer_ship_id'), self::SIDE_LIST, 'killer_ship_id'),
                'places' => $this->rankedPlaces($kills, self::SIDE_LIST),
            ];
        });
    }

    /**
     * The ban that hides this pilot's kills, or null, and when it ends, if it does. "isProven" is whether the banned
     * account had shown the pilot to be its own. If not, the pilot can be somebody else's, whom the page then tells how
     * to get it back; and when no kill is hidden, because the false ones were removed, nothing is said of the ban.
     * Neither is it of a pilot whom another account has verified since, nor of one who was taken off the board.
     *
     * @return array{ban: array{isProven: bool}|null, banEnds: int|null}
     */
    private static function banOn(Player $player): array
    {
        $bans = $player->removed_key !== null ? collect()
            : Ban::query()->current()->where('player_id', $player->id)->where('is_taken_over', false)->get();
        $isProven = $bans->contains('is_proven', true);

        if ($bans->isEmpty() || (! $isProven && ! Kill::query()->isKill()->where('killer_id', $player->id)->exists())) {
            return ['ban' => null, 'banEnds' => null];
        }

        return [
            'ban' => ['isProven' => $isProven],
            'banEnds' => $bans->contains('ends_at', null) ? null : $bans->max('ends_at')->getTimestamp(),
        ];
    }

    /**
     * @param  'all'|'kills'|'losses'  $show
     * @return array{data: list<array<string, mixed>>, older: string|null, newest: string|null}
     */
    public function pilotFeed(Player $player, string $show, string $url, ?string $cursor): array
    {
        $kills = match ($show) {
            'kills' => Kill::query()->onTheBoard()->where('killer_id', $player->id),
            'losses' => Kill::query()->onTheBoard()->where('victim_id', $player->id),
            'all' => Kill::query()->onTheBoard()->where(fn (Builder $query) => $query->where('killer_id', $player->id)->orWhere('victim_id', $player->id)),
        };

        return $this->linked($this->pageOf(self::pilotKey($player->id).".feed.{$show}", $kills, $cursor), $url, $cursor, self::shown($show));
    }

    /**
     * What is known about one organization: how much its present members did, also before they joined, who they are,
     * what they destroyed most and where.
     *
     * @return array{tally: array{kills: array{total: int, confirmed: int}, losses: array{total: int, confirmed: int}}, pilots: list<array<string, mixed>>, marks: list<array{ship: array<string, mixed>, count: int}>, places: list<array<string, mixed>>}
     */
    public function organizationFacts(Organization $organization): array
    {
        return $this->keepFresh(self::organizationKey($organization->id), function () use ($organization): array {
            $members = $this->membersOf($organization);
            $kills = fn (): Builder => $this->reportedKills('all')->whereIn('killer_id', $members);

            return [
                'tally' => ['kills' => self::score($kills()), 'losses' => self::score($this->reportedKills('all')->whereIn('victim_id', $members))],
                'pilots' => $this->rankedPilots($kills),
                'marks' => $this->shipCounts($kills(), self::SIDE_LIST),
                'places' => $this->rankedPlaces($kills, self::SIDE_LIST),
            ];
        });
    }

    /**
     * @param  'all'|'kills'|'losses'  $show
     * @return array{data: list<array<string, mixed>>, older: string|null, newest: string|null}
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

        return $this->linked($this->page($kills, $cursor), $url, $cursor, self::shown($show));
    }

    /**
     * What is known about one ship type: kills scored with it, how often it was lost, who hunts it and where.
     *
     * @return array{tally: array{kills: array{total: int, confirmed: int}, losses: array{total: int, confirmed: int}}, pilots: list<array<string, mixed>>, places: list<array<string, mixed>>}
     */
    public function shipFacts(Ship $ship): array
    {
        return $this->keepFresh(self::KEPT."ship.{$ship->id}", function () use ($ship): array {
            $classIds = $this->classIds($ship);
            $lost = fn (): Builder => $this->reportedKills('all')->whereIn('ship_id', $classIds);

            return [
                'tally' => ['kills' => self::score($this->reportedKills('all')->whereIn('killer_ship_id', $classIds)), 'losses' => self::score($lost())],
                'pilots' => $this->rankedPilots($lost),
                'places' => $this->rankedPlaces($lost, self::SIDE_LIST),
            ];
        });
    }

    /**
     * @param  'all'|'kills'|'losses'  $show
     * @return array{data: list<array<string, mixed>>, older: string|null, newest: string|null}
     */
    public function shipFeed(Ship $ship, string $show, string $url, ?string $cursor): array
    {
        $classIds = $this->classIds($ship);
        $kills = Kill::query()->onTheBoard()->where(fn (Builder $query) => match ($show) {
            'kills' => $query->whereIn('killer_ship_id', $classIds),
            'losses' => $query->whereIn('ship_id', $classIds),
            'all' => $query->whereIn('killer_ship_id', $classIds)->orWhereIn('ship_id', $classIds),
        });

        return $this->linked($this->page($kills, $cursor), $url, $cursor, self::shown($show));
    }

    public function hasKillsAt(string $system, ?string $place): bool
    {
        // Postgres answers a NUL character with an error instead of "not found".
        return ! str_contains($system.$place, "\0")
            && $this->killsAt($system, $place)->exists();
    }

    /**
     * The same star system and place as an address names, as the board spells them, when only upper and lower case are
     * different; null when it knows neither. Looked for in lists that are kept anyway: asked in lower case, the
     * database would go through every kill for each wrong address somebody tries.
     *
     * @return array{string, string|null}|null
     */
    public function spelledPlace(string $system, ?string $place): ?array
    {
        $wanted = mb_strtolower($system.'/'.($place ?? $system));

        foreach ($place === null ? $this->knownSystems() : $this->knownPlaces() as $known) {
            if (mb_strtolower("{$known['system']}/{$known['place']}") === $wanted) {
                return [(string) $known['system'], $place === null ? null : $known['place']];
            }
        }

        return null;
    }

    /**
     * What is known about a star system or one place in it. A system also lists its deadliest places.
     *
     * @return array{tally: array{day: array{total: int, confirmed: int}, week: array{total: int, confirmed: int}, all: array{total: int, confirmed: int}}, pilots: list<array<string, mixed>>, ships: list<array<string, mixed>>, places: list<array<string, mixed>>}
     */
    public function placeFacts(string $system, ?string $place): array
    {
        return $this->keepLinked(self::placeKey($system, $place), function () use ($system, $place): array {
            $kills = fn (string $period = 'all'): Builder => $this->killsAt($system, $place, $this->reportedKills($period));

            return [
                'tally' => ['day' => self::score($kills('day')), 'week' => self::score($kills('week')), 'all' => self::score($kills())],
                'pilots' => $this->rankedPilots($kills),
                'ships' => $this->shipCounts($kills(), self::SIDE_LIST),
                'places' => $place === null ? $this->rankedPlaces($kills, (int) config('killboard.leaderboards.positions')) : [],
            ];
        });
    }

    /**
     * @return array{data: list<array<string, mixed>>, older: string|null, newest: string|null}
     */
    public function placeFeed(string $system, ?string $place, string $url, ?string $cursor): array
    {
        return $this->linked($this->pageOf(self::placeKey($system, $place).'.feed', $this->killsAt($system, $place), $cursor), $url, $cursor);
    }

    /**
     * Star systems, and places whose name or system contains the text, the systems first and then the deadliest places.
     * When there are none, those whose name or system is the text but for a typing mistake: the fewest mistakes first.
     * A star system is a row whose place is the system itself.
     *
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    public function placesNamed(string $text, int $limit): array
    {
        $all = [...$this->knownSystems(), ...$this->knownPlaces()];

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
     * Every place that has a page, the deadliest first.
     *
     * @return list<array{system: string|null, place: string, url: string|null, kills: int}>
     */
    private function knownPlaces(): array
    {
        return $this->keepFresh(self::KEPT.'places', fn (): array => $this->rankedPlaces(
            fn (): Builder => $this->reportedKills('all')->whereNotNull('system'), self::SEARCHED_PLACES,
        ));
    }

    /**
     * Shows a kill that was just recorded or changed to the next visitor: on the front page and, when the caller says
     * which kills it is about, on the pages of their killers and victims and in the lists of their star systems and
     * places. Rankings are left alone: they are expensive and refresh themselves within a minute.
     *
     * One kind of kill does not wait that minute: one that is told both as a kill and as off the board
     * (KillStanding::AtControls). It has just left the board or come back, so its own page and perhaps the page of its
     * place are gone or new, and what links to them or counts them must not go on as before. When the kill was on the
     * board of confirmed kills, all of that is built again at once: that board, the ships, the places and the numbers
     * of the week on the front page, and what is known about its star system and its place, where it was and where it
     * is. It had the reports of two accounts, so nobody can make this happen alone.
     *
     * An unconfirmed kill can be made and taken back by one person as often as they like, so for it nothing expensive
     * is built again at once. All these are only told that a kill has left, and one from before is not shown for
     * longer than the minute after it was made (keepLinked). The same goes for kills that are deleted.
     *
     * Still following within the minute: the numbers of organizations and of ship types, the search, and the star
     * systems to choose from on the kills page.
     *
     * Forgetting reaches only the machine that does it. With several machines each keeps these pages on its own disk,
     * and the others never hear of the kill. So nothing may count on being forgotten: every entry also ends by itself,
     * a list after a few seconds and a pilot's numbers like the rankings.
     *
     * @param  iterable<Kill>  $kills  the kills this is about; one that moved to another pilot or place, left the board or came back
     *                                 also as it was before, and the kills that are suspicious or no longer suspicious because of it
     * @param  iterable<int|null>  $pilots  ids of pilots whose pages changed without a kill, or that were noted while many kills changed
     * @param  iterable<array{string|null, string|null}>  $places  star system and place, noted in the same way
     * @param  bool  $killsAreGone  whether kills were deleted that are not among those above
     */
    public function refresh(iterable $kills = [], iterable $pilots = [], iterable $places = [], bool $killsAreGone = false): void
    {
        $keys = [self::FRONT_KEY];

        foreach (collect($kills)->groupBy(fn (Kill $kill): int => $kill->id) as $asItIsAndWas) {
            $leftOrCameBack = $asItIsAndWas->contains(fn (Kill $kill): bool => $kill->standing === KillStanding::AtControls);

            $isBuiltAgain = $leftOrCameBack && $asItIsAndWas->contains(self::isCounted(...));

            foreach ($asItIsAndWas as $kill) {
                array_push($keys, ...self::pilotKeys($kill->killer_id), ...self::pilotKeys($kill->victim_id), ...self::placeKeys($kill->system, $kill->place));

                if ($isBuiltAgain) {
                    array_push($keys, ...self::placeFactKeys($kill->system, $kill->place));
                }
            }

            if ($isBuiltAgain) {
                array_push(
                    $keys, self::DANGEROUS_PLACES_KEY, self::ACTIVITY_KEY, self::SHIPS_OF_THE_WEEK_KEY,
                    ...array_map(fn (string $period): string => self::rankingsKey('confirmed', $period), self::RANKED_PERIODS),
                );
            }

            $killsAreGone = $killsAreGone || $leftOrCameBack;
        }

        foreach ($pilots as $playerId) {
            array_push($keys, ...self::pilotKeys($playerId));
        }

        foreach ($places as [$system, $place]) {
            array_push($keys, ...self::placeKeys($system, $place));
        }

        if ($killsAreGone) {
            $this->cache()->put(self::KILL_LEFT_KEY, now()->getTimestamp(), self::cacheSeconds()[1]);
        }

        foreach (array_unique($keys) as $key) {
            $this->cache()->forget($key);
        }
    }

    /**
     * Shows to the next visitor that all kills of these pilots are gone or back, because a ban has begun or is taken
     * back: on their pages, on those of the pilots they destroyed ships of, of their organizations and of the places.
     * The lists that are expensive follow within a minute, as for every kill that leaves the board (refresh).
     *
     * When a ban ends by itself nobody says so here, and every page follows with its own time.
     *
     * @param  list<int>  $pilots
     */
    public function refreshKillsOf(array $pilots): void
    {
        if ($pilots === []) {
            return;
        }

        $kills = fn (): Builder => Kill::query()->isKill()->whereIn('killer_id', $pilots);
        $places = $kills()->select('system', 'place')->distinct()->toBase()->get()->map(fn (object $row): array => [$row->system, $row->place]);
        $victims = $kills()->whereNotNull('victim_id')->distinct()->limit(self::VICTIMS_TOLD)->pluck('victim_id');

        $this->refresh(pilots: [...$pilots, ...$victims], places: $places, killsAreGone: true);

        foreach (Player::query()->whereKey($pilots)->whereNotNull('organization_id')->distinct()->pluck('organization_id') as $organizationId) {
            $this->cache()->forget(self::organizationKey($organizationId));
        }

        // A place can be on the board with these kills only.
        $this->sitemap->refresh();
    }

    /**
     * Shows to the next visitor that these kills have left the board or are back, because they are held or no longer are.
     *
     * @param  iterable<Kill>  $kills
     */
    public function refreshHeld(iterable $kills): void
    {
        $this->refresh($kills, killsAreGone: true);
        // A place can be on the board with these kills only.
        $this->sitemap->refresh();
    }

    /**
     * The first page of the feed, and what tells it from the page it was before. The number of reports is left out of
     * that, because the page does not show it: every bystander's report would have all open boards ask again.
     *
     * @return array{page: array{data: list<array<string, mixed>>, next: string|null}, version: string}
     */
    private function front(): array
    {
        return $this->keepBriefly(self::FRONT_KEY, function (): array {
            $page = $this->page(Kill::query()->onTheBoard(), null);
            $shown = array_map(fn (array $kill): array => Arr::except($kill, 'reports'), $page['data']);

            return ['page' => $page, 'version' => hash('xxh128', serialize($shown))];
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
     * A page of kills with the address of the next one, and of the first one when this is an older one. Both keep the
     * chosen list.
     *
     * @param  array{data: list<array<string, mixed>>, next: string|null}  $page
     * @param  array<string, string>  $filters
     * @return array{data: list<array<string, mixed>>, older: string|null, newest: string|null}
     */
    private function linked(array $page, string $url, ?string $cursor, array $filters = []): array
    {
        return [
            'data' => $page['data'],
            'older' => $page['next'] === null ? null : $url.'?'.http_build_query([...$filters, 'cursor' => $page['next']]),
            'newest' => $this->isOlderPage($cursor) ? $url.($filters === [] ? '' : '?'.http_build_query($filters)) : null,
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
     * The kills of one leaderboard within the period.
     *
     * @param  'unconfirmed'|'confirmed'  $board
     * @return Builder<Kill>
     */
    private function killsOf(string $board, string $period): Builder
    {
        return $this->within($board === 'confirmed' ? Kill::query()->counted() : Kill::query()->unconfirmed(), $period);
    }

    /**
     * Every kill the apps reported from a real server within the period, whatever its standing: what every number and
     * list outside the leaderboards is made of. A ship blown up from its own controls is no kill, and not among them.
     *
     * @return Builder<Kill>
     */
    private function reportedKills(string $period): Builder
    {
        return $this->within(Kill::query()->onTheBoard()->live(), $period);
    }

    /**
     * How many of these kills there are and how many of them are confirmed, with one question for both.
     *
     * @param  Builder<Kill>  $kills
     * @return array{total: int, confirmed: int}
     */
    private static function score(Builder $kills): array
    {
        $row = $kills->selectRaw('count(*) as total, '.self::CONFIRMED.' as confirmed')->toBase()->first();

        return ['total' => (int) $row->total, 'confirmed' => (int) $row->confirmed];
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
     * The pilots with the most of these kills. Each also says how many of them are confirmed, except on a leaderboard,
     * whose kills are all of one kind.
     *
     * @param  Closure(): Builder<Kill>  $kills
     * @return list<array{pilot: array<string, mixed>, kills: int, confirmed?: int, marks: list<array<string, mixed>>}>
     */
    private function rankedPilots(Closure $kills, bool $isOneBoard = false): array
    {
        $counts = $kills()->whereNotNull('killer_id')
            ->groupBy('killer_id')->selectRaw('killer_id, count(*) as total, '.self::CONFIRMED.' as confirmed')
            ->orderByDesc('total')->orderBy('killer_id')
            ->limit((int) config('killboard.leaderboards.positions'))
            ->toBase()->get()->keyBy('killer_id');

        $players = Player::query()->with('organization')->findMany($counts->keys())->keyBy('id');
        $marks = $this->marksOf($kills, $counts->keys()->all());

        return $counts->map(fn (object $row, int $playerId): array => [
            'pilot' => Present::pilot($players[$playerId]),
            'kills' => (int) $row->total,
            ...($isOneBoard ? [] : ['confirmed' => (int) $row->confirmed]),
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
     * Expensive answers that link to kills or places. They are kept like the others, but once a kill has left the
     * board, one that was made before that is not shown for longer than a minute. Otherwise the first visitor in ten
     * minutes would be led to a kill that is gone. No answer is made more than once a minute for it, however often
     * kills come and go. The old one stays until the new one is there, so whoever comes meanwhile gets the old one
     * instead of making a new one too. The old one is also what a visitor gets when making the new one fails.
     *
     * @template T of array
     *
     * @param  Closure(): T  $build
     * @return T
     */
    private function keepLinked(string $key, Closure $build): array
    {
        $make = fn (): array => ['madeAt' => now()->getTimestamp(), 'lists' => $build()];
        $kept = $this->keepFresh($key, $make);

        if ($kept['madeAt'] <= min((int) $this->cache()->get(self::KILL_LEFT_KEY), now()->getTimestamp() - self::cacheSeconds()[0])) {
            // Stored the way flexible() does it, which has no way to replace what is still good for it.
            $made = rescue(fn (): mixed => $this->cache()->lock("{$key}.lock", 30)->get(fn (): array => tap($make(), fn (array $made): bool => $this->cache()->putMany([
                $key => $made,
                CacheRepository::FLEXIBLE_CREATED_KEY_PREFIX.$key => now()->getTimestamp(),
            ], self::cacheSeconds()[1]))));
            $kept = is_array($made) ? $made : $kept;
        }

        return $kept['lists'];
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
        return $this->cache()->flexible($key, self::cacheSeconds(), $build, ['seconds' => 30]);
    }

    /**
     * For how long an expensive answer is fresh, and when it ends.
     *
     * @return array{int, int}
     */
    private static function cacheSeconds(): array
    {
        return config('killboard.leaderboards.cache_seconds');
    }

    private function cache(): Repository
    {
        return Cache::store(config('killboard.cache_store'));
    }

    /**
     * Whether this kill is on the board of confirmed kills: what Kill::counted() asks the database, for a kill at hand.
     */
    private static function isCounted(Kill $kill): bool
    {
        return $kill->standing === KillStanding::Counted && in_array($kill->environment, Kill::REAL_SERVERS, true);
    }

    private static function rankingsKey(string $board, string $period): string
    {
        return self::KEPT."rankings.{$board}.{$period}";
    }

    private static function pilotKey(int $playerId): string
    {
        return self::KEPT."pilot.{$playerId}";
    }

    private static function organizationKey(int $organizationId): string
    {
        return self::KEPT."organization.{$organizationId}";
    }

    private static function placeKey(string $system, ?string $place): string
    {
        return self::KEPT.'place.'.sha1("{$system}/{$place}");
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
     * The lists a kill at this place is on: that of its star system and that of the place itself. What is known about
     * them besides is expensive and stays.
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
