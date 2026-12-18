<?php

namespace App\Services\Kills;

use App\Enums\ReporterRole;
use App\Models\Kill;
use App\Models\KillReport;
use App\Services\Places\PlaceNames;
use App\Services\Ships\ShipCatalog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

/**
 * Makes one kill out of everything that was reported about it. The result depends on the stored reports alone, so it
 * can be made again after one of them is gone.
 *
 * - Who destroyed whose ship: the victim's or the killer's own app is believed, if that pilot was known before. When
 *   such apps say different things, or none of them reported, it is what most accounts say, and else the earliest
 *   report.
 * - The kill is made from the reports that say this, and from no others: the reason and the ship from the first of
 *   them, the killer's ship from that killer's own app only, the place from the victim's app, else the killer's, else
 *   a witness's.
 * - The kill is confirmed when it arrived twice: as a kill from the killer's own app and as a loss from the victim's
 *   own app. Nobody has to do anything for that. One account alone can say anything, and a bystander can be anybody's
 *   second account; the two sides of a kill are far harder to come by. Standings decides whether a confirmed kill
 *   counts.
 */
class KillMerger
{
    public function __construct(
        private readonly Pilots $pilots,
        private readonly ShipCatalog $ships,
        private readonly PlaceNames $places,
        private readonly Standings $standings,
    ) {}

    /**
     * @return list<Kill> other kills that count or no longer count because of this one (Standings)
     */
    public function merge(Kill $kill): array
    {
        $all = $kill->reports()->oldest('id')->get();
        $reports = $this->agreeing($kill, $all);
        $decisive = $reports->first();

        if ($decisive === null) {
            return [];
        }

        $before = ['killer_id' => $kill->killer_id, 'victim_game_id' => $kill->victim_game_id, 'standing' => $kill->standing];
        $victimGameId = $decisive->victim_game_id ?? $kill->victim_game_id;
        $victimId = $victimGameId === $kill->victim_game_id ? $kill->victim_id : null;

        $killers = $reports->first(fn (KillReport $report): bool => $report->role === ReporterRole::Killer
            && $report->killer_id !== null && isset($report->payload['pilot_ship_class']));

        $kill->fill([
            'killer_id' => $decisive->killer_id,
            'reason' => $decisive->payload['reason'],
            'ship_id' => $this->ships->forClassName($decisive->payload['vehicle_class'])->id,
            'killer_ship_id' => $killers === null ? null : $this->ships->forClassName($killers->payload['pilot_ship_class'])->id,
            'victim_game_id' => $victimGameId,
            'victim_id' => $victimId ?? $this->pilots->byGameId($kill->environment, $victimGameId)?->id,
            'game_version' => $reports->pluck('payload.game_version')->filter()->first(),
            'reports_count' => $all->count(),
            ...$this->place($reports),
        ])->save();

        return $this->standings->settle($kill, self::isConfirmed($reports), $before);
    }

    /**
     * Whether the killer's own app and the victim's own app both sent the kill, from two accounts.
     *
     * @param  Collection<int, KillReport>  $reports  reports that say the same
     */
    private static function isConfirmed(Collection $reports): bool
    {
        $killers = self::accounts($reports->where('role', ReporterRole::Killer));
        $victims = self::accounts($reports->where('role', ReporterRole::Victim));

        return $killers->isNotEmpty() && $victims->isNotEmpty() && $killers->merge($victims)->unique()->count() > 1;
    }

    /**
     * The reports that say what the kill goes by, the one it is made from first.
     *
     * @param  Collection<int, KillReport>  $reports
     * @return Collection<int, KillReport>
     */
    private function agreeing(Kill $kill, Collection $reports): Collection
    {
        $trusted = fn (Collection $told): int => self::accounts($told->where('is_trusted', true))->count();

        // Sorting keeps the order of the reports among stories that are as good as each other.
        return $reports
            ->sortBy([['is_trusted', 'desc'], ['id', 'asc']])
            ->groupBy(fn (KillReport $report): string => $report->killer_id.' destroyed the ship of '.($report->victim_game_id ?? $kill->victim_game_id))
            ->sortBy([
                fn (Collection $one, Collection $other): int => $trusted($other) <=> $trusted($one),
                fn (Collection $one, Collection $other): int => self::accounts($other)->count() <=> self::accounts($one)->count(),
            ])
            ->first() ?? new Collection;
    }

    /**
     * The accounts these reports come from. A deleted account is still the one it was.
     *
     * @param  Collection<int, KillReport>  $reports
     * @return BaseCollection<int, string>
     */
    private static function accounts(Collection $reports): BaseCollection
    {
        return $reports->toBase()->map(fn (KillReport $report): string => (string) ($report->user_id ?? $report->former_account))->unique()->values();
    }

    /**
     * The place the most trusted report names. A report that knows only the star system is used when no
     * report knows more.
     *
     * @param  Collection<int, KillReport>  $reports
     * @return array{system: string|null, place: string|null, place_code: string|null, place_source: string|null}
     */
    private function place(Collection $reports): array
    {
        $trust = [ReporterRole::Victim, ReporterRole::Killer, ReporterRole::Witness];

        $places = $reports
            ->sortBy(fn (KillReport $report): int => (int) array_search($report->role, $trust, true))
            ->toBase()
            ->map(fn (KillReport $report): array => $this->places->resolve($report->payload['place'] ?? null));
        $system = $places->pluck('system')->filter()->first();

        $place = $places->first(fn (array $place): bool => $place['place'] !== null)
            ?? $places->first(fn (array $place): bool => $place['system'] !== null)
            ?? ['system' => null, 'place' => null, 'place_code' => null, 'place_source' => null];

        return [...$place, 'system' => $place['system'] ?? $system];
    }
}
