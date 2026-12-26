<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** A bill that was closed. It is never changed; money given back is a bill of its own with minus. */
class Bill extends Model
{
    use AppendOnly, BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['tables' => 'array', 'lines' => 'array', 'why' => 'array', 'payments' => 'array', 'split' => 'array', 'buyer' => 'array', 'vat_in' => 'boolean', 'vat_rate' => 'float', 'at' => 'datetime', 'day' => 'date:Y-m-d'];
}
