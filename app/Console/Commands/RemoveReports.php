<?php

namespace App\Console\Commands;

use App\Models\Kill;
use App\Models\KillReport;
use App\Services\Kills\Moderation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;

/**
 * For false kills. The number is the one in the address of any of them: /kills/123.
 */
#[Signature('reports:remove {kill : The number of a false kill} {--report= : Which report, when several accounts reported that kill} {--ban : Also ban the account} {--force : Do not ask}')]
#[Description('Remove everything the account behind a false kill has reported')]
class RemoveReports extends Command
{
    public function handle(Moderation $moderation): int
    {
        $kill = Kill::query()->with('reports.user')->find($this->argument('kill'));

        if ($kill === null) {
            $this->components->error('There is no kill with this number.');

            return self::FAILURE;
        }

        $report = $kill->reports->count() === 1 ? $kill->reports->sole() : $kill->reports->find($this->option('report'));

        if ($report === null) {
            $this->components->error('Several accounts reported this kill. Say which one with --report=');
            $this->table(['Report', 'Account', 'Saw it as'], $kill->reports->map(fn (KillReport $report): array => [
                $report->id, $this->account($report), $report->role->value,
            ]));

            return self::FAILURE;
        }

        $count = $moderation->reportsOfTheSameAccount($report)->count();
        $question = "Remove {$count} reports of {$this->account($report)}".($this->option('ban') ? ' and ban the account' : '').'? This cannot be undone.';

        if (! $this->option('force') && ! confirm($question, default: false)) {
            return self::FAILURE;
        }

        $user = $report->user;
        $removed = $moderation->removeReports($report);
        $this->components->info("{$count} reports removed; {$removed} kills are gone with them.");

        if ($this->option('ban')) {
            if ($user === null) {
                $this->components->warn('The account was deleted before, so there is nobody to ban.');
            } else {
                $moderation->ban($user);
                $this->components->info('The account is banned.');
            }
        }

        return self::SUCCESS;
    }

    private function account(KillReport $report): string
    {
        return $report->user === null ? 'a deleted account' : "{$report->user->name} (account {$report->user->id})";
    }
}
