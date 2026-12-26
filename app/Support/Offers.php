<?php

namespace App\Support;

use App\Models\Record;
use Carbon\CarbonImmutable;

/** Coupons, happy hours and one-free-with-one. ui/src/lib/offers.ts counts the same way. */
class Offers
{
    /** @param list<array{item: string, category: ?string, qty: float, price: int}> $lines */
    public static function discount(Record $offer, array $lines, CarbonImmutable $at): int
    {
        $o = $offer->data;
        $sub = (int) array_sum(array_map(fn (array $l): int => Calc::round($l['price'] * $l['qty']), $lines));
        $now = $at->format('H:i');
        $from = $o['from'] ?? null;
        $to = $o['to'] ?? null;
        if (! $offer->is_active || $sub < ($o['min'] ?? 0) || (($o['until'] ?? null) && $at->format('Y-m-d') > $o['until']) || (($o['days'] ?? []) !== [] && ! in_array($at->dayOfWeek, $o['days'], false))
            || ($from && $now < $from) || ($to && $now > $to) || (($o['limit'] ?? null) && ($o['used'] ?? 0) >= $o['limit'])) {
            return 0;
        }
        $any = ($o['items'] ?? []) === [] && ($o['categories'] ?? []) === [];
        $mine = array_values(array_filter($lines, fn (array $l): bool => $any || in_array($l['item'], $o['items'] ?? [], true) || in_array($l['category'] ?? '', $o['categories'] ?? [], true)));
        $base = (int) array_sum(array_map(fn (array $l): int => Calc::round($l['price'] * $l['qty']), $mine));
        $off = match ($o['type']) {
            'percent' => Calc::round($base * $o['value'] / 100),
            'amount' => min($base, (int) $o['value']),
            default => self::free($mine, (int) ($o['buy'] ?? 1), (int) ($o['free'] ?? 1)),
        };

        return isset($o['most']) && $o['most'] > 0 ? min($off, (int) $o['most']) : $off;
    }

    /** The cheapest ones are free. */
    private static function free(array $lines, int $buy, int $free): int
    {
        $prices = [];
        foreach ($lines as $l) {
            array_push($prices, ...array_fill(0, max(0, min(500, (int) floor($l['qty']))), $l['price']));
        }
        sort($prices);

        return (int) array_sum(array_slice($prices, 0, intdiv(count($prices), $buy + $free) * $free));
    }
}
