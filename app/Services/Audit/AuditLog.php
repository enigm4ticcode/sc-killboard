<?php

namespace App\Services\Audit;

use App\Enums\AuditAction;
use App\Models\AuditEntry;
use Illuminate\Support\Facades\Auth;

/**
 * The log for the owner of the site: what happened to accounts, and what the people who run the site did. It is on the
 * admin pages, and goes to the owner's channel in Discord when one is set up (App\Services\Discord\OwnerRelay).
 *
 * Numbers only, never a name: see App\Models\AuditEntry. Entries go after a year (routes/console.php), as the page
 * "Legal and privacy" says.
 */
class AuditLog
{
    public const int KEEP_DAYS = 365;

    /**
     * Who did it is whoever is signed in. With nobody signed in it was a command, or the app of the account itself.
     *
     * @param  int|null  $accountId  the account it happened to
     * @param  array<string, int|string>  $details  no names
     * @param  int|null  $actorId  who did it, for what goes on after their request
     */
    public function record(AuditAction $action, ?int $accountId = null, array $details = [], ?int $actorId = null): void
    {
        $actor = $actorId ?? Auth::id();

        AuditEntry::query()->create([
            'action' => $action,
            'actor_id' => $actor === null ? null : (int) $actor,
            'account_id' => $accountId,
            'details' => $details === [] ? null : $details,
        ]);
    }
}
