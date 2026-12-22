<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Kills\Moderation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;

/**
 * For somebody who makes kills up, when the kills are to stay. reports:remove --ban takes them back as well.
 */
#[Signature('accounts:ban {account : The number of the account, as reports:suspicious shows it} {--force : Do not ask}')]
#[Description('Stop an account from reporting kills and signing in, and keep its kills')]
class BanAccount extends Command
{
    public function handle(Moderation $moderation): int
    {
        $user = User::query()->find((int) $this->argument('account'));

        if ($user === null) {
            $this->components->error('There is no account with this number.');

            return self::FAILURE;
        }

        if ($user->banned_at !== null) {
            $this->components->info("Account {$user->id} is banned already.");

            return self::SUCCESS;
        }

        $pilots = $user->players()->orderBy('name_key')->pluck('name')->implode(', ') ?: 'none';
        $question = "Ban {$user->name} (account {$user->id})? Pilots: {$pilots}. Its {$user->killReports()->count()} reports stay.";

        if (! $this->option('force') && ! confirm($question, default: false)) {
            return self::FAILURE;
        }

        $moderation->ban($user);
        $this->components->info("Account {$user->id} is banned. Its kills are still on the board, and its pilots belong to nobody. accounts:unban {$user->id} takes the ban back.");

        return self::SUCCESS;
    }
}
