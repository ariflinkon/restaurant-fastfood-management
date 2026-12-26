<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** One line in the book of the store room. */
class Move extends Model
{
    use AppendOnly, BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['qty' => 'float', 'day' => 'date:Y-m-d'];
}
