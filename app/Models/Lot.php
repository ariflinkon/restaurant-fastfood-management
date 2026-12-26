<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One purchase of a good, so that what came first is used first. */
class Lot extends Model
{
    use BelongsToShop, Synced;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['got_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d', 'qty' => 'float', 'left' => 'float'];

    public function good(): BelongsTo
    {
        return $this->belongsTo(Good::class);
    }
}
