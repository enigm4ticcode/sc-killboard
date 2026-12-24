<?php

namespace App\Http\Controllers\Admin;

use App\Enums\KillStanding;
use App\Enums\ReporterRole;
use App\Models\Kill;
use App\Models\KillReport;
use App\Services\Board;
use App\Services\Kills\Moderation;
use App\Services\Kills\Protections;
use App\Services\Kills\ReportingAccount;
use App\Support\AdminText;
use App\Support\Present;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * One kill: which accounts told the site about it, and taking it off the board.
 */
class KillController extends AdminController
{
    public function show(Request $request, string $kill, Protections $protections): Response
    {
        $found = Kill::query()->with([...Board::KILL_RELATIONS, 'reports.user'])->findOrFail(self::number($kill));
        $isOffTheBoard = $found->standing === KillStanding::AtControls;
        $heldUntil = $isOffTheBoard ? null : $protections->heldUntil($found);
        $hasPage = Kill::query()->onTheBoard()->whereKey($found->id)->exists();

        return $this->page('Kill', [
            'kill' => Present::kill($found),
            'why' => AccountController::why($found),
            'hasPage' => $hasPage,
            'isHidden' => ! $hasPage && ! $isOffTheBoard && $heldUntil === null,
            'heldUntil' => $heldUntil?->toJSON(),
            'from' => self::accountBefore($request)?->key(),
            'reports' => $found->reports->sortBy('id')->values()->map(fn (KillReport $report): array => [
                'id' => $report->id,
                'account' => ReportingAccount::behind($report)->key(),
                'name' => $report->user === null ? null : AccountController::name($report->user),
                'isBanned' => $report->user?->isBanned() ?? false,
                'from' => AdminText::say(match ($report->role) {
                    ReporterRole::Killer => 'kill.from_killer',
                    ReporterRole::Victim => 'kill.from_victim',
                    ReporterRole::Witness => 'kill.from_witness',
                }),
                'at' => $report->created_at->toJSON(),
            ]),
        ]);
    }

    public function destroy(Request $request, string $kill, Moderation $moderation): RedirectResponse
    {
        $report = KillReport::query()->where('kill_id', self::number($kill))->oldest('id')->first();
        $account = self::accountBefore($request) ?? ($report === null ? null : ReportingAccount::behind($report));
        $removed = $moderation->removeKillsSoon(collect([self::number($kill)]), $request->user()->id);

        // Back to whose kills they were going through. Of a deleted account nothing may be left now.
        return ($account?->exists() ? to_route('admin.accounts.show', $account->key()) : to_route('admin'))->with('notice', AdminText::say($removed['kills'] === 0 ? 'notice.kill_was_gone' : 'notice.kill_removed', ['number' => $kill]));
    }

    /**
     * The account whose page led to this kill.
     */
    private static function accountBefore(Request $request): ?ReportingAccount
    {
        $key = $request->query('from');

        return is_string($key) ? ReportingAccount::fromKey($key) : null;
    }

    /**
     * More digits than an id can have would be an error in the database instead of "not found".
     */
    private static function number(string $kill): int
    {
        abort_if(strlen($kill) > 18, 404);

        return (int) $kill;
    }
}
