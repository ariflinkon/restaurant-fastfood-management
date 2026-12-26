<?php

namespace App\Support;

use App\Exceptions\Refused;
use App\Models\Record;
use Carbon\CarbonImmutable;

/** Dishes and what they cost, by size, by what is added and by where they are eaten. */
class Menu
{
    /** @param array<string, mixed> $item @return array<string, mixed> */
    public static function variant(array $item, ?string $id): array
    {
        return collect($item['variants'])->firstWhere('id', $id) ?? $item['variants'][0];
    }

    /** @param list<string> $addons @return list<array{id: string, name: string, price: int}> */
    public static function addons(array $item, array $addons): array
    {
        if ($addons === []) {
            return [];
        }
        $all = Record::where('kind', 'addons')->whereIn('uuid', $item['addons'] ?? [])->get()->flatMap(fn (Record $r): array => $r->data['options'])->keyBy('id');

        return array_map(fn (string $id): array => isset($all[$id]) ? ['id' => $id, 'name' => $all[$id]['name'], 'price' => (int) $all[$id]['price']]
            : throw new Refused('MENU', 'অ্যাড-অনটি মেনুতে নেই।', 'This add-on is not on the menu.'), array_values($addons));
    }

    /** The price of one, without what is added. A price of its own for parcels, deliveries or a platform comes before the usual one. */
    public static function price(array $item, ?string $variant, string $type, ?string $platform): int
    {
        $v = self::variant($item, $variant);
        $own = $v['prices'][$type === 'platform' ? (string) $platform : ($type === 'pre' ? 'parcel' : $type)] ?? null;

        return (int) ($own ?? $v['price']);
    }

    /** Whether it can be ordered at this moment. @param array<string, mixed> $item */
    public static function open(array $item, CarbonImmutable $at): bool
    {
        if (($item['out'] ?? null) === $at->format('Y-m-d')) {
            return false;
        }
        $slots = $item['slots'] ?? [];
        if ($slots === []) {
            return true;
        }
        $now = $at->format('H:i');
        $ramadan = (bool) (Tenant::shop()->setting('ramadan')['on'] ?? false);

        return collect(Tenant::shop()->setting('slots'))->contains(fn (array $s): bool => in_array($s['id'], $slots, true) && (! ($s['ramadan'] ?? false) || $ramadan) && $now >= $s['from'] && $now <= $s['to']);
    }
}
