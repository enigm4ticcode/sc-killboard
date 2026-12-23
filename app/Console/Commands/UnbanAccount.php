<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Kills\Moderation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;

/**
 * For a ban that was a mistake. Reports that were removed do not come back.
 */
#[Signature('accounts:unban {account : The number of the account} {--force : Do not ask}')]
#[Description('Let a banned account and its pilots report kills again')]
class UnbanAccount extends Command
{
    public function handle(Moderation $moderation): int
    {
        $user = User::query()->find((int) $this->argument('account'));

        if ($user === null) {
            $this->components->error('There is no account with this number.');

            return self::FAILURE;
        }

        if (! $user->isBanned()) {
            $this->components->info("Account {$user->id} is not banned.");

            return self::SUCCESS;
        }

        $question = "Let account {$user->id}, banned on {$user->banned_at->toDateString()}, with {$user->killReports()->count()} reports, report again, and show the kills of its pilots again?";

        if (! $this->option('force') && ! confirm($question, default: false)) {
            return self::FAILURE;
        }

        $moderation->unban($user);
        $this->components->info("Account {$user->id} is no longer banned.");

        return self::SUCCESS;
    }
}
