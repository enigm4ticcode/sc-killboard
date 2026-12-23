<?php

namespace App\Console\Commands;

use App\Enums\AdminRole;
use App\Enums\AuditAction;
use App\Models\Player;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;

/**
 * Who is a full admin. Only here: whoever takes over an admin's account cannot make another one. Sub-admins are chosen
 * on the admin pages; "--remove" takes either away.
 */
#[Signature('accounts:admin {account : The number of the account, or the name of one of its pilots} {--remove : Take it away again} {--force : Do not ask}')]
#[Description('Make an account an admin of the site, or no longer')]
class ManageAdmin extends Command
{
    public function handle(AuditLog $log): int
    {
        $user = $this->account((string) $this->argument('account'));

        if ($user === null) {
            $this->components->error('There is no account with this number or pilot.');

            return self::FAILURE;
        }

        $isWanted = ! $this->option('remove');
        $had = $user->admin_role;

        if ($isWanted && $user->isBanned()) {
            $this->components->error("Account {$user->id} is banned.");

            return self::FAILURE;
        }

        if ($had === ($isWanted ? AdminRole::Full : null)) {
            $this->components->info("Account {$user->id} is ".($isWanted ? 'an admin already.' : 'not an admin.'));

            return self::SUCCESS;
        }

        $question = $isWanted
            ? "Let {$user->name} (account {$user->id}) do everything on the admin pages: ban accounts, remove kills, choose sub-admins?"
            : "Take the admin pages away from {$user->name} (account {$user->id})?";

        if (! $this->option('force') && ! confirm($question, default: false)) {
            return self::FAILURE;
        }

        $user->forceFill(['admin_role' => $isWanted ? AdminRole::Full : null])->save();
        $log->record($isWanted ? AuditAction::AdminAdded : AuditAction::AdminRemoved, $user->id, ['role' => ($isWanted ? AdminRole::Full : $had)->value]);
        $this->components->info($isWanted
            ? "{$user->name} (account {$user->id}) is an admin now. The account page has a link to the admin pages."
            : "Account {$user->id} is no longer an admin.");

        return self::SUCCESS;
    }

    private function account(string $text): ?User
    {
        return preg_match('/^\d{1,18}$/D', $text) === 1
            ? User::query()->find((int) $text)
            : Player::findByName($text)?->user;
    }
}
