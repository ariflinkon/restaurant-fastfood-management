<?php

namespace App\Models;

use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Audit extends Model
{
    public const UPDATED_AT = null;

    use AppendOnly, BelongsToShop;

    protected $guarded = ['id', 'shop_id'];

    protected $casts = ['details' => 'array'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
