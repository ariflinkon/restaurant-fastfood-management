<?php

namespace App\Services;

use App\Models\Good;
use App\Models\Record;
use App\Support\Units;
use Illuminate\Support\Collection;

/** What goes into a dish, and what that costs at the average buying price of today. */
class Cookbook
{
    /** @var Collection<string, Record> */
    private Collection $recipes;

    /** @var Collection<string, Good> by uuid */
    private Collection $goods;

    public function __construct()
    {
        $this->recipes = Record::where('kind', 'recipe')->where('is_active', true)->get()->keyBy(fn (Record $r): string => $r->data['of'].'/'.($r->data['variant'] ?? ''));
        $this->goods = Good::all()->keyBy('uuid');
    }

    public function good(string $uuid): ?Good
    {
        return $this->goods[$uuid] ?? null;
    }

    /** Net amounts of a recipe become what has to be taken: a kilo of fish that loses a fifth when it is cleaned needs a quarter more. @return array<string, float> uuid of the good => g, ml or pieces */
    private function lines(Record $recipe, float $times): array
    {
        $all = [];
        foreach ($recipe->data['lines'] as $line) {
            if (! ($good = $this->goods[$line['good']] ?? null)) {
                continue;
            }
            $all[$good->uuid] = ($all[$good->uuid] ?? 0) + $line['qty'] * Units::factor($good, $line['unit']) * $times / (1 - min(95, $good->trim) / 100);
        }

        return $all;
    }

    /** @param array<string, mixed> $item @param list<string> $addons @return array<string, float> for one */
    public function dish(string $uuid, array $item, ?string $variant, array $addons = []): array
    {
        $size = collect($item['variants'])->firstWhere('id', $variant) ?? $item['variants'][0];
        $own = $this->recipes["$uuid/{$size['id']}"] ?? null;
        $general = $this->recipes["$uuid/"] ?? null;
        $all = $own ? $this->lines($own, 1 / ($own->data['makes'] ?? 1)) : ($general ? $this->lines($general, (float) ($size['portion'] ?? 1) / ($general->data['makes'] ?? 1)) : []);
        foreach ($addons as $addon) {
            if ($recipe = $this->recipes["$addon/"] ?? null) {
                foreach ($this->lines($recipe, 1 / ($recipe->data['makes'] ?? 1)) as $good => $qty) {
                    $all[$good] = ($all[$good] ?? 0) + $qty;
                }
            }
        }

        return $all;
    }

    public function has(string $uuid): bool
    {
        return $this->recipes->keys()->contains(fn (string $key): bool => str_starts_with($key, "$uuid/"));
    }

    /** What is needed to make this much of something half-ready: spices, sauce, dough, minced meat. @return array<string, float>|null */
    public function making(Good $semi, float $qty): ?array
    {
        $recipe = $this->recipes["$semi->uuid/"] ?? null;
        if ($recipe === null) {
            return null;
        }
        $makes = (float) ($recipe->data['makes'] ?? 1) * Units::factor($semi, $recipe->data['unit'] ?? $semi->base);

        return $this->lines($recipe, $qty / $makes);
    }

    /** Paisa for one g, ml or piece. Something half-ready that was never made yet costs what its recipe costs. */
    public function unitCost(Good $good, int $deep = 0): float
    {
        if ($good->avg_cost > 0 || $good->kind !== 'semi' || $deep > 5) {
            return $good->avg_cost;
        }

        return $this->cost($this->making($good, 1) ?? [], $deep + 1);
    }

    /** @param array<string, float> $needs */
    public function cost(array $needs, int $deep = 0): float
    {
        $sum = 0;
        foreach ($needs as $uuid => $qty) {
            $sum += $qty * $this->unitCost($this->goods[$uuid], $deep);
        }

        return $sum;
    }

    /** What has to be bought: half-ready goods are opened up to what they are made of. @param array<string, float> $needs @return array<string, float> */
    public function raw(array $needs, int $deep = 0): array
    {
        $all = [];
        foreach ($needs as $uuid => $qty) {
            $good = $this->goods[$uuid];
            $parts = $good->kind === 'semi' && $deep < 6 ? $this->making($good, $qty) : null;
            foreach ($parts === null ? [$uuid => $qty] : $this->raw($parts, $deep + 1) as $one => $n) {
                $all[$one] = ($all[$one] ?? 0) + $n;
            }
        }

        return $all;
    }
}
