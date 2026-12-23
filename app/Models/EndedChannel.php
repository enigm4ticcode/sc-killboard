<?php

namespace App\Models;

use Database\Factories\EndedChannelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tells a player that a channel in Discord which somebody else ran, and where their kills were posted too, has ended.
 * It stays until they have read it (App\Services\Discord\Channels, routes/console.php).
 */
#[Fillable(['user_id', 'name', 'owner_id'])]
class EndedChannel extends Model
{
    /** So many days it waits to be read. */
    public const int KEEP_DAYS = 365;

    /** @use HasFactory<EndedChannelFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who ran it. Nobody once they have deleted their account.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id')->whereNull('closed_at');
    }
}
