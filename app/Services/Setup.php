<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Member;
use App\Models\Shop;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Opens a shop: its owner and one branch. Nothing else is there before the owner enters it. */
class Setup
{
    /** @param array{id: ?int, name: string, phone?: ?string} $owner @param array<string, mixed> $more */
    public function open(string $name, array $owner, array $more = []): Shop
    {
        return DB::transaction(function () use ($name, $owner, $more): Shop {
            $shop = Shop::create($more + ['uuid' => (string) Str::uuid(), 'hub_user_id' => $owner['id'], 'slug' => $this->slug($name), 'tv_token' => Str::random(24), 'name' => $name, 'phone' => Phone::clean($owner['phone'] ?? null), 'settings' => [], 'active_at' => now()]);
            Tenant::for($shop, function () use ($owner): void {
                $branch = Branch::create(['name' => 'প্রধান শাখা']);
                Member::create(['branch_id' => $branch->id, 'hub_user_id' => $owner['id'], 'name' => $owner['name'], 'role' => 'owner']);
            });

            return $shop;
        });
    }

    private function slug(string $name): string
    {
        $base = trim(Str::limit(Str::slug($name), 40, ''), '-');
        $slug = strlen($base) >= 3 ? $base : 'khabar-'.Str::lower(Str::random(6));

        return Shop::where('slug', $slug)->exists() ? "$slug-".Str::lower(Str::random(4)) : $slug;
    }
}
