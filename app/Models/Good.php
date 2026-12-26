<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** Something in the store room: bought, or made here from other goods. */
class Good extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['is_active' => 'boolean', 'units' => 'array', 'low' => 'float', 'trim' => 'float', 'avg_cost' => 'float', 'last_cost' => 'float'];
}
