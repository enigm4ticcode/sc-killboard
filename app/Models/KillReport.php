<?php

namespace App\Models;

use App\Enums\ReporterRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one pilot's app said about a destroyed ship. Several reports can describe the same kill, and
 * App\Services\Kills\KillMerger makes the kill from them. "is_trusted" is a report of the victim or the killer
 * whose game number was already known to be theirs. "killer_id" and "victim_game_id" are what the report says
 * happened: who destroyed whose ship. The payload holds no names and no numbers of people.
 *
 * Reports outlive the account: without them nobody could undo what a forger did who deleted the account afterwards.
 */
#[Fillable(['kill_id', 'user_id', 'role', 'key', 'killer_id', 'victim_game_id', 'is_trusted', 'payload'])]
class KillReport extends Model
{
    protected function casts(): array
    {
        return ['role' => ReporterRole::class, 'is_trusted' => 'boolean', 'payload' => 'array'];
    }

    /**
     * @return BelongsTo<Kill, $this>
     */
    public function kill(): BelongsTo
    {
        return $this->belongsTo(Kill::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
