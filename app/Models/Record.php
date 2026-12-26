<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** What is only written down: dishes, recipes, tables, bookings, papers. App\Support\Kinds says what each kind holds and who may see it. */
class Record extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['data' => 'array', 'day' => 'date:Y-m-d', 'is_active' => 'boolean'];
}
