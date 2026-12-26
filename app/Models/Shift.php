<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;

/** From opening the drawer to counting it. */
class Shift extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['notes' => 'array', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];
}
