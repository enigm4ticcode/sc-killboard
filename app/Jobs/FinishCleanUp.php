<?php

namespace App\Jobs;

use App\Models\KillReport;
use App\Services\Kills\Moderation;
use App\Services\Kills\ReportingAccount;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Goes on with what an admin has started and was too much to wait for: a part of it each time, and then a new job for
 * the rest. A part that fails is tried again; what is gone already is not missed.
 */
class FinishCleanUp implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public int $timeout = 60;

    /**
     * @param  int  $adminId  who started it
     * @param  string|null  $account  whose reports or kills (ReportingAccount::key)
     * @param  list<int>|null  $killIds  only these kills, the newest first, or everything the account has reported
     * @param  int|null  $lastReportId  one of its reports: a deleted account is found by its reports alone
     */
    public function __construct(
        public readonly int $adminId,
        public readonly ?string $account,
        public readonly ?array $killIds = null,
        public readonly ?int $lastReportId = null,
    ) {}

    public function handle(Moderation $moderation): void
    {
        $report = $this->lastReportId === null ? null : KillReport::query()->find($this->lastReportId);
        $account = match (true) {
            $report !== null => ReportingAccount::behind($report),
            $this->account !== null => ReportingAccount::fromKey($this->account),
            default => null,
        };

        if ($this->killIds !== null) {
            $moderation->removeKillsSoon(collect($this->killIds), $this->adminId, $account?->userId);
        } elseif ($account !== null) {
            $moderation->removeReportsSoon($account, $this->adminId);
        }
    }
}
