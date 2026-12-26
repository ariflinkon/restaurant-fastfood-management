<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** One dish of an order. Every waiter adds rows of his own, so nobody writes over somebody else. */
class OrderItem extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['addons' => 'array', 'uses' => 'array', 'is_combo' => 'boolean', 'qty' => 'float', 'billed' => 'float', 'sent_at' => 'datetime', 'cooking_at' => 'datetime', 'ready_at' => 'datetime', 'served_at' => 'datetime'];
}
