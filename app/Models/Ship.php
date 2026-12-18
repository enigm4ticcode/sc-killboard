<?php

namespace App\Models;

use App\Enums\ShipKind;
use Database\Factories\ShipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A ship or vehicle, keyed on the class name the game writes to its log (e.g. "AEGS_Gladius_Dunlevy").
 * A variant without a picture of its own borrows the one of its base ship. Class names that go by one name
 * (a paint, a display model) are listed as one ship: all but one point at the one whose page they share.
 */
#[Fillable([
    'class_name', 'name', 'manufacturer_code', 'manufacturer_name', 'kind', 'length', 'beam', 'base_ship_id',
    'image_source_url', 'image_hash', 'image_checked_at', 'details_synced_at', 'listed_as_id',
])]
class Ship extends Model
{
    /** @use HasFactory<ShipFactory> */
    use HasFactory;

    protected $attributes = ['kind' => 'ship'];

    protected function casts(): array
    {
        return [
            'kind' => ShipKind::class,
            'length' => 'float',
            'beam' => 'float',
            'image_checked_at' => 'datetime',
            'details_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Ship, $this>
     */
    public function baseShip(): BelongsTo
    {
        return $this->belongsTo(Ship::class, 'base_ship_id');
    }

    /**
     * The ship whose page and place in the lists this one shares; none when it stands for itself.
     *
     * @return BelongsTo<Ship, $this>
     */
    public function listedAs(): BelongsTo
    {
        return $this->belongsTo(Ship::class, 'listed_as_id');
    }

    /**
     * @return HasMany<Kill, $this>
     */
    public function kills(): HasMany
    {
        return $this->hasMany(Kill::class);
    }
}
