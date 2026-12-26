<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

abstract class Controller
{
    /** A record of this shop. The number of a record of another shop is simply not there. */
    protected static function own(string $table, ?Closure $more = null): Exists
    {
        $rule = Rule::exists($table, 'id')->where('shop_id', Tenant::id());

        return $more ? $rule->where($more) : $rule;
    }

    protected static function like(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }
}
