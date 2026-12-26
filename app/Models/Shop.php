<?php

namespace App\Models;

use App\Support\Defaults;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** A tenant: one restaurant owner with all branches and all data. */
class Shop extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['settings' => 'array', 'access' => 'array', 'access_checked_at' => 'datetime', 'active_at' => 'datetime', 'backup_at' => 'datetime', 'delete_requested_at' => 'datetime'];

    /** A setting of this restaurant, or the one every restaurant starts with. */
    public function setting(string $key): mixed
    {
        return $this->settings[$key] ?? Defaults::settings()[$key] ?? null;
    }

    /** New orders are possible while the package runs, in the days after it, and until the drawer is counted when it ends in the middle of the work. */
    public function isRunning(): bool
    {
        return $this->suspended_reason === null && (in_array($this->access['status'] ?? null, ['active', 'grace'], true) || $this->finishing());
    }

    /** The package ended while the shop was open: the shift that was open then can still be finished, for a day at most. */
    public function finishing(): bool
    {
        $end = max((int) ($this->access['grace_until'] ?? 0), (int) ($this->access['ends_at'] ?? 0));

        return ($this->access['status'] ?? null) === 'expired' && $end > 0 && time() < $end + 86400
            && DB::table('shifts')->where('shop_id', $this->id)->whereNull('closed_at')->where('opened_at', '<=', date('Y-m-d H:i:s', $end))->exists();
    }

    /** What the package allows. null: no limit; a key the package does not have: 0 or no. */
    public function allows(string $key): mixed
    {
        $all = $this->access['entitlements'] ?? null;

        return is_array($all) ? ($all[$key] ?? (array_key_exists($key, $all) ? null : 0)) : null;
    }

    /** Whether the package runs here: 'web' in a browser, 'android' in the phone app. */
    public function runsOn(string $platform): bool
    {
        $all = $this->access['entitlements']['platforms'] ?? null;

        return ! is_array($all) || in_array($platform, $all, true);
    }

    public function logoUrl(): ?string
    {
        return $this->logo ? url('media/'.$this->uuid.'/'.basename($this->logo)) : null;
    }
}
