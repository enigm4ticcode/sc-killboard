<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A name the game showed to one account for a code, in whatever language that game runs. One account counts
 * once per name.
 */
#[Fillable(['code', 'name', 'name_key', 'system', 'user_id'])]
class PlaceSighting extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
