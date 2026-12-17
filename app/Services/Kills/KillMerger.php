<?php

namespace App\Services\Kills;

use App\Enums\ReporterRole;
use App\Models\Kill;
use App\Models\KillReport;
use App\Services\Places\PlaceNames;
use App\Services\Ships\ShipCatalog;
use Illuminate\Database\Eloquent\Collection;

/**
 * Makes one kill out of everything that was reported about it. The result depends on the stored reports alone, so it
 * can be made again after one of them is gone.
 *
 * - Who destroyed which ship, and why, comes from one report. One that names a killer wins against one that calls it
 *   an own loss: nobody can talk away a kill others saw. Then the victim's and the killer's own apps win, if these
 *   pilots were known before, and then the earliest report.
 * - The killer's ship comes from that killer's own app only.
 * - The place comes from the victim's app, else the killer's, else a witness's.
 */
class KillMerger
{
    public function __construct(
        private readonly Pilots $pilots,
        private readonly ShipCatalog $ships,
        private readonly PlaceNames $places,
    ) {}

    public function merge(Kill $kill): void
    {
        $reports = $kill->reports()->oldest('id')->get();
        $decisive = $reports->sortBy([
            ['is_own_loss', 'asc'],
            ['is_trusted', 'desc'],
            ['id', 'asc'],
        ])->first();

        if ($decisive === null) {
            return;
        }

        $killers = $reports->first(fn (KillReport $report): bool => $report->role === ReporterRole::Killer
            && $report->killer_id !== null && $report->killer_id === $decisive->killer_id
            && isset($report->payload['pilot_ship_class']));

        $kill->fill([
            'killer_id' => $decisive->killer_id,
            'is_own_loss' => $decisive->is_own_loss,
            'reason' => $decisive->payload['reason'],
            'ship_id' => $this->ships->forClassName($decisive->payload['vehicle_class'])->id,
            'killer_ship_id' => $killers === null ? null : $this->ships->forClassName($killers->payload['pilot_ship_class'])->id,
            'victim_id' => $kill->victim_id ?? $this->pilots->byGameId($kill->environment, $kill->victim_game_id)?->id,
            'game_version' => $reports->pluck('payload.game_version')->filter()->first(),
            'reports_count' => $reports->count(),
            ...$this->place($reports),
        ])->save();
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
