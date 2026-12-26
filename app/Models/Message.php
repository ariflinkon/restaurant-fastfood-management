<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    use BelongsToShop, HasUuids;

    protected $guarded = ['shop_id'];

    protected $casts = ['parts' => 'integer', 'cost' => 'integer'];
}
