<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Our own resized WebP copy of a ship picture. Kept in the database (base64) because the web machine has
 * no permanent disk; served from /ship-images/{hash}-{size}.webp, which the browser may keep forever.
 */
#[Fillable(['hash', 'size', 'width', 'height', 'contents'])]
class ShipImage extends Model
{
    public const UPDATED_AT = null;
}
