<?php

namespace App\Services\Kills;

use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Models\Kill;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is answerable for the suspicious kills on the board (Kill::isSuspicious()). For the owner of the site alone: a
 * suspicious kill is a reason to look, and no page and no answer to an app says anything of this.
 *
 * An account is answerable for a suspicious kill that it reported as the killer, and for one that it alone reported.
 * Whoever only confirmed or saw what others reported is not.
 */
class SuspiciousAccounts
{
    /** Why a kill is suspicious: of a confirmed one the standing says it, of an unconfirmed one the column beside it. */
    private const string REASON = "case when kills.standing = '".KillStanding::Unconfirmed->value."' then kills.suspicion else kills.standing end";

    /** The pilot who lost the ship, or the number in the game when nobody knows who that is. */
    private const string UNNAMED_VICTIM = 'case when kills.victim_id is null then kills.victim_game_id end';

    /**
     * The accounts with the most suspicious kills, the most first. "against" is whose ships they destroyed most often
     * in these kills, and the account of that pilot, which can be a second account of the same person.
     *
     * @param  int|null  $days  only kills of the past days
     * @return list<array{account: int|null, former: string|null, name: string|null, isBanned: bool, pilots: list<string>, suspicious: int, tooMany: int, sameVictim: int, kills: int, against: array{pilot: string|null, number: string|null, account: int|null, kills: int}, latest: int}>
     */
    public function most(int $limit, ?int $days = null): array
    {
        $accounts = $this->tally($limit, $days);
        $against = $this->mostlyAgainst($accounts, $days)->keyBy(self::key(...));
        $users = User::query()->leftJoin('players', 'players.user_id', '=', 'users.id')
            ->whereKey($accounts->pluck('user_id')->filter())->orderBy('players.name_key')
            ->get(['users.id', 'users.name', 'users.banned_at', 'users.banned_until', 'users.closed_at', 'players.name as pilot'])->groupBy('id');

        return $accounts->map(function (object $row) use ($against, $users): array {
            $user = $users->get($row->user_id);
            $victim = $against[self::key($row)];

            return [
                'account' => $row->user_id,
                'former' => $row->former_account,
                'name' => $user?->first()->closed_at === null ? $user?->first()->name : null,
                'isBanned' => $user?->first()->isBanned() ?? false,
                'pilots' => $user === null ? [] : $user->pluck('pilot')->filter()->values()->all(),
                'suspicious' => (int) $row->suspicious,
                'tooMany' => (int) $row->suspicious - (int) $row->same_victim,
                'sameVictim' => (int) $row->same_victim,
                'kills' => (int) $row->kills,
                'against' => ['pilot' => $victim->pilot, 'number' => $victim->number, 'account' => $victim->account, 'kills' => (int) $victim->kills],
                'latest' => (int) $row->latest,
            ];
        })->all();
    }

    /**
     * The suspicious kills one account is answerable for, the newest first.
     *
     * @return Builder<Kill>
     */
    public function killsOf(ReportingAccount $account): Builder
    {
        return $this->answeredFor(null)
            ->where(fn (Builder $reports) => $account->userId !== null
                ? $reports->where('kill_reports.user_id', $account->userId)
                : $reports->where('kill_reports.former_account', $account->former ?? ''))
            ->select('kills.*')
            ->orderByDesc('kills.destroyed_at')->orderByDesc('kills.id');
    }

    /**
     * @return Collection<int, object> an account a row; one that was deleted has a former_account in place of a user_id
     */
    private function tally(int $limit, ?int $days): Collection
    {
        $most = $this->answeredFor($days)
            ->groupBy('kill_reports.user_id', 'kill_reports.former_account')
            ->select('kill_reports.user_id', 'kill_reports.former_account')
            ->selectRaw('count(*) as suspicious, max(kills.id) as latest')
            ->selectRaw('sum(case when '.self::REASON.' = ? then 1 else 0 end) as same_victim', [KillStanding::SameVictim->value])
            ->orderByDesc('suspicious')->orderByDesc('latest')
            ->limit($limit);

        return DB::query()->fromSub($most, 'most')->select('most.*')
            ->selectSub($this->kills($days)
                ->join('kill_reports', 'kill_reports.kill_id', '=', 'kills.id')
                ->where(fn (Builder $reports) => $reports
                    ->whereColumn('kill_reports.user_id', 'most.user_id')->orWhereColumn('kill_reports.former_account', 'most.former_account'))
                ->selectRaw('count(*)'), 'kills')
            ->orderByDesc('suspicious')->orderByDesc('latest')
            ->get();
    }

    /**
     * For each of these accounts the pilot, or the number, they have the most suspicious kills against.
     *
     * @param  Collection<int, object>  $accounts
     * @return Collection<int, object>
     */
    private function mostlyAgainst(Collection $accounts, ?int $days): Collection
    {
        $victims = $this->answeredFor($days)
            ->where(fn (Builder $reports) => $reports
                ->whereIn('kill_reports.user_id', $accounts->pluck('user_id')->filter())
                ->orWhereIn('kill_reports.former_account', $accounts->pluck('former_account')->filter()))
            ->groupBy('kill_reports.user_id', 'kill_reports.former_account', 'kills.victim_id')->groupByRaw(self::UNNAMED_VICTIM)
            ->select('kill_reports.user_id', 'kill_reports.former_account', 'kills.victim_id')
            ->selectRaw(self::UNNAMED_VICTIM.' as number, count(*) as kills')
            ->selectRaw('row_number() over (partition by kill_reports.user_id, kill_reports.former_account order by count(*) desc, max(kills.id) desc) as position');

        return DB::query()->fromSub($victims, 'victims')->where('position', 1)
            ->leftJoin('players', 'players.id', '=', 'victims.victim_id')
            ->get(['victims.user_id', 'victims.former_account', 'victims.number', 'victims.kills', 'players.name as pilot', 'players.user_id as account']);
    }

    /**
     * Suspicious kills, each with the reports of the accounts that are answerable for it.
     *
     * @return Builder<Kill>
     */
    private function answeredFor(?int $days): Builder
    {
        return $this->kills($days)->suspicious()
            ->join('kill_reports', 'kill_reports.kill_id', '=', 'kills.id')
            ->where(fn (Builder $reports) => $reports
                ->where('kills.reports_count', 1)
                ->orWhere(fn (Builder $reports) => $reports
                    ->where('kill_reports.role', ReporterRole::Killer)->whereColumn('kill_reports.killer_id', 'kills.killer_id')));
    }

    /**
     * What the board counts, with the kills that a ban hides: somebody may still want to remove those for good. A
     * made-up kill on a test server is worth nothing to anybody.
     *
     * @return Builder<Kill>
     */
    private function kills(?int $days): Builder
    {
        return Kill::query()->isKill()->live()
            ->when($days !== null, fn (Builder $kills) => $kills->where('destroyed_at', '>=', now()->subDays((int) $days)));
    }

    private static function key(object $row): string
    {
        return "{$row->user_id}/{$row->former_account}";
    }
}
