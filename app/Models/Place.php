<?php

namespace App\Models;

use Database\Factories\PlaceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A planet, moon, station or other place in a star system, as places:sync found it. "name_key" is the name
 * in lower case; "kind" is the source's own word ("Moon", "Manmade").
 */
#[Fillable(['system', 'name', 'name_key', 'kind'])]
class Place extends Model
{
    /** @use HasFactory<PlaceFactory> */
    use HasFactory;
}
