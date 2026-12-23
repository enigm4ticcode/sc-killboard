<?php

namespace App\Console\Commands;

use App\Enums\BanLength;
use App\Models\User;
use App\Services\Kills\Moderation;
use App\Support\AdminText;
use App\Support\UtcTime;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;

/**
 * For somebody who makes kills up, when the kills are to come back after the ban. reports:remove --ban deletes them for good.
 */
#[Signature('accounts:ban {account : The number of the account, as reports:suspicious shows it} {--for=forever : How long: 1d, 3d, 7d, 14d, 30d, 90d, 180d, 365d or forever} {--force : Do not ask}')]
#[Description('Stop an account and its pilots from reporting kills, for a time or for good, and hide their kills meanwhile')]
class BanAccount extends Command
{
    public function handle(Moderation $moderation): int
    {
        $user = User::query()->find((int) $this->argument('account'));

        if ($user === null) {
            $this->components->error('There is no account with this number.');

            return self::FAILURE;
        }

        $length = BanLength::tryFrom((string) $this->option('for'));

        if ($length === null) {
            $this->components->error('--for is one of '.implode(', ', array_column(BanLength::cases(), 'value')).'.');

            return self::FAILURE;
        }

        $pilots = $user->players()->orderBy('name_key')->pluck('name')->implode(', ') ?: 'none';
        $question = ($user->isBanned() ? "Account {$user->id} is banned already. " : '')
            ."Ban {$user->name} (account {$user->id}) ".AdminText::say("length.{$length->value}", locale: 'en')."? Pilots: {$pilots}. Their kills are hidden while the ban lasts, and their pages say that they are banned.";

        if (! $this->option('force') && ! confirm($question, default: false)) {
            return self::FAILURE;
        }

        $moderation->ban($user, $length);
        $end = $user->banned_until === null ? 'for good' : 'until '.UtcTime::say($user->banned_until, 'en');
        $this->components->info("Account {$user->id} is banned {$end}. The kills of its pilots are hidden while the ban lasts. accounts:unban {$user->id} takes the ban back.");

        return self::SUCCESS;
    }
}
