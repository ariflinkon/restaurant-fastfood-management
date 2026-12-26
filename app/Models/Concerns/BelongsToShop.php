<?php

namespace App\Models\Concerns;

use App\Models\Shop;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Every query of this model is limited to the shop of the request, and fails when there is none. */
trait BelongsToShop
{
    protected static function bootBelongsToShop(): void
    {
        static::addGlobalScope('shop', fn (Builder $query) => $query->where($query->qualifyColumn('shop_id'), Tenant::id()));
        static::creating(function ($model): void {
            $model->shop_id = Tenant::id();
        });
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
