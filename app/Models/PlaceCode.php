<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What a word in the game's codes stands for: "stanton1b" is Aberdeen in Stanton, "manfred" the system Nyx
 * (no place). Codes are in lower case and without signs.
 */
#[Fillable(['code', 'system', 'place'])]
class PlaceCode extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';
}
