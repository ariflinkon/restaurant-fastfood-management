<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** A table, a parcel or a delivery, from the first dish to the bill. */
class Order extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['tables' => 'array', 'data' => 'array', 'day' => 'date:Y-m-d', 'due_at' => 'datetime', 'billed_at' => 'datetime', 'at' => 'datetime', 'closed_at' => 'datetime'];
}
