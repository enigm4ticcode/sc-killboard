<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of the log: what happened, to which account and by whom. People are in it by the number of their account
 * and pilots by their number here, never by name: a name in it would outlive the account, or a pilot who asked to be
 * taken off the board. Whoever writes to it goes through App\Services\Audit\AuditLog.
 */
#[Fillable(['action', 'actor_id', 'account_id', 'details'])]
class AuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['action' => AuditAction::class, 'actor_id' => 'integer', 'account_id' => 'integer', 'details' => 'array'];
    }
}
