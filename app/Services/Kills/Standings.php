<?php

namespace App\Services\Kills;

use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Models\Kill;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;

/**
 * Decides which leaderboard a kill is on. A kill is confirmed when the killer's app and the victim's app both sent it
 * (KillMerger). Either way it is on no leaderboard, and called suspicious, when it is one too many: more ships than a
 * pilot plausibly destroys in a while, or one more ship of a victim whose ships the pilot destroyed again and again.
 * That is what invented kills look like, and kills two people, or one person with two accounts, arrange between them.
 * The limits are in config/killboard.php and are told to nobody outside.
 *
 * A kill is only as good as who told it: both sides, or else the app of the pilot it is credited to, or else others
 * alone. It is judged by the kills of the same pilot in the time before it that are told at least as well, and by
 * nothing else. So nobody can make a pilot's own kills suspicious by crediting that pilot with invented ones, and the
 * invented ones are caught all the same, whoever they name.
 *
 * The result can be made again at any time. A kill that arrives late, changes or disappears can change the ones after
 * it, which is why those are judged again. Two reports at the very same moment can leave one of them a step behind;
 * the pilot's next kill soon after puts that right.
 *
 * A ship the credited pilot blew up or crashed from its own controls (KillStanding::AtControls) is no kill, for as
 * long as the stored reports say so (KillMerger). Meanwhile it is never compared with anything: it is not one of the
 * pilot's kills. Like every standing it is worked out again from the reports each time, and never kept because it was
 * there before: a report that said so wrongly can be outweighed or removed, and then the kill is back.
 */
class Standings
{
    private const int TEN_MINUTES = 600;

    private const int DAY = 86400;

    /** How well a kill is told, from others alone to both sides. */
    private const int BY_OTHERS = 1;

    private const int BY_THE_KILLER = 2;

    private const int BY_BOTH_SIDES = 3;

    /**
     * Gives a kill its standing after its reports were merged, and judges again the kills that depend on it.
     *
     * @param  bool  $isConfirmed  whether the killer's app and the victim's app both sent the kill
     * @param  array{killer_id: int|null, victim_game_id: string|null, standing: KillStanding|null}  $before  what the
     *                                                                                                        kill said before the merge
     * @param  bool  $killerWasAtControls  whether the app of the pilot the kill is credited to says that this pilot
     *                                     had just let go of the ship's controls. Such a ship is no kill, confirmed
     *                                     or not
     * @return list<Kill> the other kills that are suspicious or no longer suspicious because of this one. The pages of
     *                    their victims and places show them too, so whoever keeps pages has to hear of them: each knows
     *                    its killer, its victim and its place, and little else
     */
    public function settle(Kill $kill, bool $isConfirmed, array $before, bool $killerWasAtControls = false): array
    {
        $standing = match (true) {
            $killerWasAtControls => KillStanding::AtControls,
            $isConfirmed => KillStanding::Counted,
            default => KillStanding::Unconfirmed,
        };
        $previous = $before['standing'] ?? KillStanding::Unconfirmed;
        $wasAtControls = $previous === KillStanding::AtControls;
        $isSameStory = $before['killer_id'] === $kill->killer_id && $before['victim_game_id'] === $kill->victim_game_id;

        // Another report changes nothing about a kill that both sides had told before, nor about a ship that is no
        // kill. It can about an unconfirmed kill: the killer's own app may have told it only now.
        if (($killerWasAtControls && $wasAtControls) || ($standing->isConfirmed() && $previous->isConfirmed() && $isSameStory)) {
            return [];
        }

        // Clear of suspicion until it is judged, except that one that stays unconfirmed keeps what was found before.
        $kill->update(['standing' => $standing, 'suspicion' => $standing === $previous ? $kill->suspicion : null]);

        $killers = [$killerWasAtControls ? null : $kill->killer_id, $wasAtControls ? null : $before['killer_id']];
        $changedWithIt = [];

        foreach (array_unique(array_filter($killers)) as $killerId) {
            array_push($changedWithIt, ...$this->judgeAgain($kill->environment, $killerId, $kill->destroyed_at, $kill->destroyed_at, $kill));
        }

        return $changedWithIt;
    }

    /**
     * Judges the kills of a pilot that depend on what arrived, changed or disappeared between two moments: from the
     * first one on, and as long after the second as the limits look back.
     *
     * An app brings up to 50 kills at a time and each of them comes here, so the kills are read as plain rows.
     *
     * @param  Kill|null  $changed  told its new standing, because it is not read again from the database
     * @return list<Kill> the other kills that are suspicious or no longer suspicious now
     */
    public function judgeAgain(string $environment, int $killerId, CarbonInterface $from, CarbonInterface $to, ?Kill $changed = null): array
    {
        // A second more on both sides, because the database compares these without their milliseconds.
        // With the kills that a ban hides: they are judged as ever, so that they come back as what they are.
        $rows = Kill::query()->isKill()
            ->whereIn('environment', in_array($environment, Kill::REAL_SERVERS, true) ? Kill::REAL_SERVERS : [$environment])
            ->where('killer_id', $killerId)
            ->whereBetween('destroyed_at', [$from->copy()->subSeconds(self::DAY + 1), $to->copy()->addSeconds(self::DAY + 1)])
            ->orderBy('destroyed_at')
            ->orderBy('id')
            ->select(['id', 'destroyed_at', 'killer_id', 'victim_id', 'victim_game_id', 'system', 'place', 'standing', 'suspicion'])
            // The app of the account the pilot belongs to. Somebody else may have used the name before its owner came.
            // Of a deleted account nobody knows whose it was, and deleting one must not give its pilot a fresh start.
            ->withExists(['reports as is_told_by_killer' => fn (Builder $reports) => $reports
                ->where('role', ReporterRole::Killer)->whereColumn('kill_reports.killer_id', 'kills.killer_id')
                ->whereRaw('(kill_reports.user_id is null or kill_reports.user_id = (select players.user_id from players where players.id = kills.killer_id))')])
            ->toBase()->get()->keyBy('id');

        $judged = self::judge($rows->map(self::told(...))->values()->all());
        $changedWithIt = [];

        foreach ($rows as $id => $row) {
            if (self::milliseconds($row->destroyed_at) < $from->getTimestampMs()) {
                continue;
            }

            $kill = $id === $changed?->id ? $changed : (new Kill)->newFromBuilder($row);

            // Of an unconfirmed kill the standing says just that, and what was found stands beside it.
            $kill->fill($kill->standing->isConfirmed()
                ? ['standing' => $judged[$id]]
                : ['suspicion' => $judged[$id] === KillStanding::Counted ? null : $judged[$id]]);

            if ($kill->isDirty()) {
                $kill->save();

                if ($kill !== $changed) {
                    $changedWithIt[] = $kill;
                }
            }
        }

        return $changedWithIt;
    }

    /**
     * Each kill among those that are told at least as well.
     *
     * @param  list<array{id: int, time: int, victim: string, strength: int}>  $kills  of one pilot, the earliest first
     * @return array<int, KillStanding> what each would be if it were confirmed, by its id
     */
    private static function judge(array $kills): array
    {
        $judged = [];

        foreach ([self::BY_OTHERS, self::BY_THE_KILLER, self::BY_BOTH_SIDES] as $strength) {
            $compared = array_values(array_filter($kills, fn (array $kill): bool => $kill['strength'] >= $strength));
            $ofVictim = [];
            // The first kills that are still within the time before the one that is looked at.
            $inADay = $inTenMinutes = 0;

            foreach ($compared as $position => $kill) {
                $ofVictim[$kill['victim']] = ($ofVictim[$kill['victim']] ?? 0) + 1;

                for (; self::DAY * 1000 <= $kill['time'] - $compared[$inADay]['time']; $inADay++) {
                    $ofVictim[$compared[$inADay]['victim']]--;
                }

                while (self::TEN_MINUTES * 1000 <= $kill['time'] - $compared[$inTenMinutes]['time']) {
                    $inTenMinutes++;
                }

                if ($kill['strength'] === $strength) {
                    $judged[$kill['id']] = match (true) {
                        $ofVictim[$kill['victim']] > (int) config('killboard.counting.most_of_one_victim_in_a_day') => KillStanding::SameVictim,
                        $position - $inTenMinutes + 1 > (int) config('killboard.counting.most_in_ten_minutes'),
                        $position - $inADay + 1 > (int) config('killboard.counting.most_in_a_day') => KillStanding::TooMany,
                        default => KillStanding::Counted,
                    };
                }
            }
        }

        return $judged;
    }

    /**
     * What a stored kill is judged by. Whose ship it was is the pilot, so that a new number in the game does not make
     * a new victim of the same one.
     *
     * @return array{id: int, time: int, victim: string, strength: int}
     */
    private static function told(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'time' => self::milliseconds($row->destroyed_at),
            'victim' => $row->victim_id === null ? "number {$row->victim_game_id}" : "pilot {$row->victim_id}",
            'strength' => match (true) {
                KillStanding::from($row->standing)->isConfirmed() => self::BY_BOTH_SIDES,
                (bool) $row->is_told_by_killer => self::BY_THE_KILLER,
                default => self::BY_OTHERS,
            },
        ];
    }

    private static function milliseconds(string $time): int
    {
        return (int) (new DateTimeImmutable($time, new DateTimeZone('UTC')))->format('Uv');
    }
}
