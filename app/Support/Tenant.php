<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Member;
use App\Models\Shop;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/** The shop this request works for. Without one, nothing of any shop can be read (App\Models\Concerns\BelongsToShop). */
class Tenant
{
    private static ?Shop $shop = null;

    private static ?Member $member = null;

    private static ?Branch $branch = null;

    private static bool $chosen = false;

    private static ?int $rev = null;

    public static function use(?Shop $shop, ?Member $member = null): void
    {
        [self::$shop, self::$member, self::$branch, self::$chosen] = [$shop, $member, null, false];
    }

    /** The owner looks at another branch. */
    public static function at(Branch $branch): void
    {
        [self::$branch, self::$chosen] = [$branch, true];
    }

    /** Runs something for a shop and goes back to the one before. */
    public static function for(Shop $shop, Closure $work): mixed
    {
        $before = [self::$shop, self::$member, self::$branch, self::$chosen];
        self::use($shop);
        try {
            return $work();
        } finally {
            [self::$shop, self::$member, self::$branch, self::$chosen] = $before;
        }
    }

    /** The number of the change that is being written. The row of the shop is locked, so changes of one shop come one after the other. */
    public static function rev(): int
    {
        return self::$rev ??= self::next();
    }

    private static function next(): int
    {
        $shop = Shop::query()->whereKey(self::id())->lockForUpdate()->firstOrFail(['id', 'rev']);
        Shop::query()->whereKey($shop->id)->toBase()->update(['rev' => $shop->rev + 1]);

        return $shop->rev + 1;
    }

    /** One change: all of it or nothing, and nobody else of the shop writes meanwhile. */
    public static function change(Closure $work): mixed
    {
        return DB::transaction(function () use ($work): mixed {
            self::$rev = self::next();
            try {
                return $work();
            } finally {
                self::$rev = null;
            }
        });
    }

    public static function shop(): Shop
    {
        return self::$shop ?? throw new LogicException('No shop is chosen.');
    }

    public static function id(): int
    {
        return self::shop()->id;
    }

    public static function member(): ?Member
    {
        return self::$member;
    }

    public static function branch(): Branch
    {
        return self::$branch ??= self::$member?->branch ?? Branch::query()->orderBy('id')->firstOrFail();
    }

    /** The one branch this request may look at; null: all of them. */
    public static function seen(): ?int
    {
        return self::$chosen || (self::$member !== null && self::$member->role !== 'owner') ? self::branch()->id : null;
    }
}
