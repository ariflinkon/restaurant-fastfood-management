<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** Something a device wrote without internet that could not be done any more. A person decides. */
class Conflict extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['data' => 'encrypted:array', 'at' => 'datetime'];
}
