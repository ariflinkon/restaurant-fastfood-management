<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** One line in the book of money. A mistake gets the opposite line. */
class Entry extends Model
{
    use AppendOnly, BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['day' => 'date:Y-m-d'];
}
