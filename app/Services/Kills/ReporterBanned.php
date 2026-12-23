<?php

namespace App\Services\Kills;

use App\Models\Ban;
use RuntimeException;

/**
 * Nothing in this report counts, because of a ban on the account or on the pilot (Bans).
 */
final class ReporterBanned extends RuntimeException
{
    /**
     * @param  Ban  $ban  which can be on another account than the reporting one
     */
    public function __construct(public readonly Ban $ban)
    {
        parent::__construct("Account {$ban->user_id} is banned.");
    }
}
