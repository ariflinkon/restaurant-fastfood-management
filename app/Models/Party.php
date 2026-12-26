<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** Somebody with an account: a customer, an office or mess, a supplier, a delivery platform or one of the staff. */
class Party extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['is_active' => 'boolean', 'data' => 'array', 'birthday' => 'date:Y-m-d', 'last_at' => 'datetime'];
}
