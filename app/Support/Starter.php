<?php

namespace App\Support;

use App\Exceptions\Refused;

/**
 * Ready menus with recipes, for each kind of restaurant. The lists lie in resources/starter as plain text. Prices are only a first idea: the
 * app shows every one of them to be changed before anything is saved.
 */
class Starter
{
    /** @return list<list<string>> */
    private static function lines(string $file): array
    {
        $lines = array_filter(file(resource_path("starter/$file.txt"), FILE_IGNORE_NEW_LINES), fn (string $l): bool => $l !== '' && $l[0] !== '#');

        return array_values(array_map(fn (string $l): array => array_map(trim(...), explode('|', $l)), $lines));
    }

    /** "beef 850, egg 1" @return list<array{0: string, 1: float}> */
    private static function parts(string $text): array
    {
        return array_map(fn (string $p): array => [strtok(trim($p), ' '), (float) strtok(' ')], array_filter(explode(',', $text), fn (string $p): bool => trim($p) !== ''));
    }

    /** What the app turns into rows of its own. Recipes only for who may see costs. @return array<string, mixed> */
    public static function menu(string $type, bool $recipes): array
    {
        $set = collect(self::lines('sets'))->firstWhere(0, $type) ?? throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        $keys = explode(' ', $set[1]);
        $dishes = collect(self::lines('dishes'))->filter(fn (array $d): bool => in_array($d[0], $keys, true))->map(fn (array $d): array => ['key' => $d[0], 'name' => $d[1], 'name_en' => $d[2], 'category' => $d[3], 'icon' => $d[4], 'station' => $d[5], 'minutes' => (int) $d[6],
            'sizes' => array_map(function (string $s): array {
                [$name, $portion, $price] = array_map(trim(...), explode('=', $s));

                return ['name' => $name, 'portion' => (float) $portion, 'price' => (int) round((float) $price * 100)];
            }, explode(';', $d[7])), 'recipe' => self::parts($d[8]), 'addons' => $d[9] ?? ''])->values();
        $extras = collect(self::lines('extras'))->filter(fn (array $e): bool => $dishes->contains('addons', $e[0]))->map(fn (array $e): array => ['key' => $e[0], 'name' => $e[1], 'max' => (int) $e[2], 'options' => array_map(function (string $o): array {
            [$name, $price, $recipe] = array_map(trim(...), explode('=', $o));

            return ['name' => $name, 'price' => (int) $price * 100, 'recipe' => self::parts($recipe)];
        }, explode(';', $e[3]))])->values();
        $combos = array_map(function (string $c): array {
            [$name, $price, $parts] = array_map(trim(...), explode('=', $c));

            return ['name' => $name, 'price' => (int) $price * 100, 'parts' => array_map(fn (string $p): array => array_combine(['dish', 'size', 'qty'], [strtok($p, ':'), (int) strtok(':'), (int) strtok(':')]), explode(',', $parts))];
        }, explode(';', $set[2]));
        // Only goods that something needs, and what those are made of.
        $semi = collect(self::lines('semi'))->keyBy(0);
        $need = [...$dishes->flatMap(fn (array $d): array => array_column($d['recipe'], 0)), ...$extras->flatMap(fn (array $e): array => array_merge(...array_map(fn (array $o): array => array_column($o['recipe'], 0), $e['options']))), 'box', 'bag', 'tissue', 'gas'];
        foreach ([1, 2] as $_) {
            foreach ($need as $key) {
                isset($semi[$key]) && array_push($need, ...array_column(self::parts($semi[$key][2]), 0));
            }
        }
        $goods = collect(self::lines('goods'))->filter(fn (array $g): bool => in_array($g[0], $need, true))->map(fn (array $g): array => ['key' => $g[0], 'name' => $g[1], 'kind' => $g[2], 'base' => $g[3], 'units' => array_map(fn (string $u): array => ['name' => trim(strtok($u, ':')), 'factor' => (float) strtok(':')], array_filter(explode(',', $g[4]))),
            'cost' => $recipes ? (float) $g[5] : 0, 'category' => $g[6], 'low' => (float) $g[7], 'trim' => (float) $g[8], 'shelf' => (int) ($g[9] ?? 0) ?: null, 'makes' => $recipes && isset($semi[$g[0]]) ? (float) $semi[$g[0]][1] : null, 'recipe' => $recipes && isset($semi[$g[0]]) ? self::parts($semi[$g[0]][2]) : []])->values();
        if (! $recipes) {
            $dishes = $dishes->map(fn (array $d): array => ['recipe' => []] + $d);
            $extras = $extras->map(fn (array $e): array => ['options' => array_map(fn (array $o): array => ['recipe' => []] + $o, $e['options'])] + $e);
        }

        return ['dishes' => $dishes->all(), 'extras' => $extras->all(), 'combos' => $combos, 'goods' => $goods->all(), 'stations' => ['rice' => 'ভাত ও তরকারি', 'grill' => 'গ্রিল ও ভাজা', 'fast' => 'ফাস্টফুড', 'juice' => 'জুস ও চা']];
    }
}
