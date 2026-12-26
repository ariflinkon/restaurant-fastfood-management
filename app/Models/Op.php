<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** What a device asked for, with the answer it got. The same uuid is never done twice. */
class Op extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['result' => 'array'];
}
