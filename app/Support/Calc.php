<?php

namespace App\Support;

/** The sums of a bill. ui/src/lib/calc.ts does the same, so a bill that was written without internet is right to the paisa. */
class Calc
{
    /**
     * @param  array{sub: int, discount?: int, service_pct?: float, packing?: int, fee?: int, tips?: int, vat_rate?: float, vat_in?: bool}  $b
     * @return array{sub: int, discount: int, service: int, packing: int, fee: int, tips: int, vat: int, rounding: int, total: int}
     */
    public static function bill(array $b): array
    {
        $sub = $b['sub'];
        $discount = min($sub, max(0, $b['discount'] ?? 0));
        $service = self::round(($sub - $discount) * ($b['service_pct'] ?? 0) / 100);
        [$packing, $fee, $tips] = [$b['packing'] ?? 0, $b['fee'] ?? 0, $b['tips'] ?? 0];
        $taxable = $sub - $discount + $service + $packing;
        $rate = (float) ($b['vat_rate'] ?? 0);
        $inside = $b['vat_in'] ?? true;
        $vat = $rate <= 0 ? 0 : self::round($inside ? $taxable * $rate / (100 + $rate) : $taxable * $rate / 100);
        $exact = $taxable + ($inside ? 0 : $vat) + $fee + $tips;
        // Nobody has coins: a bill ends on a whole taka.
        $total = self::round($exact / 100) * 100;

        return ['sub' => $sub, 'discount' => $discount, 'service' => $service, 'packing' => $packing, 'fee' => $fee, 'tips' => $tips, 'vat' => $vat, 'rounding' => $total - $exact, 'total' => $total];
    }

    /** Halves go up, as in JavaScript. */
    public static function round(float $n): int
    {
        return (int) floor(round($n, 6) + 0.5);
    }

    /** What a platform keeps of a sale, by its contract. @param array<string, mixed>|null $contract */
    public static function cut(int $gross, ?array $contract): int
    {
        $commission = $gross * (float) ($contract['commission'] ?? 0) / 100;

        return self::round($commission + $commission * (float) ($contract['vat'] ?? 0) / 100 + $gross * (float) ($contract['pay'] ?? 0) / 100 + $gross * (float) ($contract['other'] ?? 0) / 100);
    }
}
