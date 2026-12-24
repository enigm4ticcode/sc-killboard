<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A kill that was held back when the site heard of it, or left the board when a protection began. Whether it still is,
 * only Kill::held() says. This is the list of what is left to do once it is not: the pages it belongs on are made anew,
 * and the channels in Discord of "user_id" get it (App\Services\Kills\Protections).
 */
#[Fillable(['kill_id', 'user_id'])]
class HeldKill extends Model
{
    public $timestamps = false;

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
