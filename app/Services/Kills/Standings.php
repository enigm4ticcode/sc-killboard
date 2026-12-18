<?php

namespace App\Services\Kills;

use App\Enums\KillStanding;
use App\Models\Kill;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Decides which confirmed kills count. A kill is confirmed when the killer's app and the victim's app both sent it
 * (KillMerger). It still does not count when it is one too many: more ships than a pilot plausibly destroys within
 * ten minutes or a day, or one more ship of a victim whose ships the pilot destroyed again and again that day. That is
 * what invented kills look like, and kills two people, or one person with two accounts, arrange between them.
 *
 * A kill is judged by the confirmed kills of the same pilot in the 24 hours before it and by nothing else, so the
 * result can be made again at any time. A kill that arrives late, or changes, can change the ones up to a day after
 * it, which is why those are judged again. (A confirmed kill never just disappears: it has the reports of two
 * accounts, and loses its confirmation first.) Two reports at the very same moment can leave one of them a
 * step behind; the pilot's next kill within the day puts that right.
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

    /**
     * Gives a kill its standing after its reports were merged, and judges again the kills that depend on it.
     *
     * @param  bool  $isConfirmed  whether the killer's app and the victim's app both sent the kill
     * @param  array{killer_id: int|null, victim_game_id: string|null, standing: KillStanding|null}  $before  what the
     *                                                                                                        kill said before the merge
     * @param  bool  $killerWasAtControls  whether the app of the pilot the kill is credited to says that this pilot
     *                                     had just let go of the ship's controls. Such a ship is no kill, confirmed
     *                                     or not
     * @return list<Kill> the other kills that count or no longer count because of this one. The pages of their victims
     *                    and places show them too, so whoever keeps pages has to hear of them: each knows its killer,
     *                    its victim and its place, and little else
     */
    public function settle(Kill $kill, bool $isConfirmed, array $before, bool $killerWasAtControls = false): array
    {
        $standing = $before['standing'] ?? KillStanding::Unconfirmed;
        $wasAtControls = $standing === KillStanding::AtControls;
        $wasConfirmed = ! $wasAtControls && $standing !== KillStanding::Unconfirmed;
        $isConfirmed = $isConfirmed && ! $killerWasAtControls;
        $isSameStory = $before['killer_id'] === $kill->killer_id && $before['victim_game_id'] === $kill->victim_game_id;

        if ($killerWasAtControls === $wasAtControls && $isConfirmed === $wasConfirmed && ($isSameStory || ! $isConfirmed)) {
            return [];
        }

        // A kill that is not confirmed is not compared with anything, and neither is what its pilot did from the
        // ship's own controls; a confirmed one counts until it is judged.
        $kill->update(['standing' => match (true) {
            $killerWasAtControls => KillStanding::AtControls,
            $isConfirmed => KillStanding::Counted,
            default => KillStanding::Unconfirmed,
        }]);

        $killers = [$isConfirmed ? $kill->killer_id : null, $wasConfirmed ? $before['killer_id'] : null];
        $withNewStanding = [];

        foreach (array_unique(array_filter($killers)) as $killerId) {
            array_push($withNewStanding, ...$this->judgeFrom($kill->environment, $killerId, $kill->destroyed_at, $kill));
        }

        return $withNewStanding;
    }

    /**
     * @param  Kill  $changed  told its new standing, because it is not read again from the database
     * @return list<Kill> the other kills whose standing changed
     */
    private function judgeFrom(string $environment, int $killerId, CarbonInterface $from, Kill $changed): array
    {
        // A second more on both sides, because the database compares these without their milliseconds.
        $kills = Kill::query()
            ->where('environment', $environment)
            ->where('killer_id', $killerId)
            ->whereNotIn('standing', [KillStanding::Unconfirmed, KillStanding::AtControls])
            ->whereBetween('destroyed_at', [$from->copy()->subSeconds(self::DAY + 1), $from->copy()->addSeconds(self::DAY + 1)])
            ->orderBy('destroyed_at')
            ->orderBy('id')
            ->get(['id', 'destroyed_at', 'killer_id', 'victim_id', 'victim_game_id', 'system', 'place', 'standing']);
        $withNewStanding = [];

        foreach ($kills as $position => $kill) {
            if ($kill->destroyed_at->lessThan($from)) {
                continue;
            }

            $standing = self::judge($kills, $position);
            $hasNewStanding = $kill->standing !== $standing;

            if ($hasNewStanding) {
                $kill->update(['standing' => $standing]);
            }

            if ($kill->is($changed)) {
                $changed->setAttribute('standing', $standing)->syncOriginalAttribute('standing');
            } elseif ($hasNewStanding) {
                $withNewStanding[] = $kill;
            }
        }

        return $withNewStanding;
    }

    /**
     * @param  Collection<int, Kill>  $kills  the confirmed kills of one pilot, the earliest first
     */
    private static function judge(Collection $kills, int $position): KillStanding
    {
        $kill = $kills[$position];
        $inTenMinutes = $inADay = $ofThisVictim = 0;

        for ($earlier = $position; $earlier >= 0; $earlier--) {
            $seconds = $kills[$earlier]->destroyed_at->diffInSeconds($kill->destroyed_at);

            if ($seconds >= self::DAY) {
                break;
            }

            $inADay++;
            $inTenMinutes += $seconds < self::TEN_MINUTES ? 1 : 0;
            $ofThisVictim += self::victim($kills[$earlier]) === self::victim($kill) ? 1 : 0;
        }

        return match (true) {
            $ofThisVictim > (int) config('killboard.counting.most_of_one_victim_in_a_day') => KillStanding::SameVictim,
            $inTenMinutes > (int) config('killboard.counting.most_in_ten_minutes'),
            $inADay > (int) config('killboard.counting.most_in_a_day') => KillStanding::TooMany,
            default => KillStanding::Counted,
        };
    }

    /**
     * Whose ship it was: the pilot, so that a new number in the game does not make a new victim of the same one.
     */
    private static function victim(Kill $kill): string
    {
        return $kill->victim_id === null ? "number {$kill->victim_game_id}" : "pilot {$kill->victim_id}";
    }
}
