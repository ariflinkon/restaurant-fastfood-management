<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** A place where food is sold, or the central kitchen. */
class Branch extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['is_active' => 'boolean', 'is_kitchen' => 'boolean'];
}
