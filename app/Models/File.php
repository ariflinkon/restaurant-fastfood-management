<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A picture. It lies encrypted in storage/app and is handed out only through the API. */
class File extends Model
{
    use BelongsToShop;

    protected $guarded = ['id', 'shop_id'];

    public function path(): string
    {
        return "files/{$this->shop_id}/{$this->uuid}";
    }
}
