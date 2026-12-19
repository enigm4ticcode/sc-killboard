<?php

namespace App\Models;

use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A pilot's main organization, as their RSI profile shows it. "icon" is the address of its emblem on RSI. Pages
 * never show it: they show the site's own copy, "picture_hash", which was made from the address in
 * "picture_source" (App\Services\Pictures\Pictures).
 */
#[Fillable(['spectrum_id', 'name', 'icon', 'picture_hash', 'picture_source'])]
class Organization extends Model
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    public function getRouteKeyName(): string
    {
        return 'spectrum_id';
    }

    /**
     * @return HasMany<Player, $this>
     */
    public function players(): HasMany
    {
        return $this->hasMany(Player::class);
    }
}
